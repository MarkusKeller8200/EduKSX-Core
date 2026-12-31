<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\EmergencyAccess;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Jwks;
use EduKSX\Core\Federation\LinkLabel;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Http\Middleware\EndFederatedSession;
use EduKSX\Core\Service\IdentServiceTokens;
use EduKSX\Core\Settings\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Probeanmeldung, technischer Teil (docs/PLAN-OIDC-CLIENT-2026-12.md §6 Etappe 5, #220): prüft Einstellungen, Discovery,
 * Schlüssel und Client-Geheimnis eines Anbieters und nennt die Adresse für die Anmeldung im Browser. Gibt nie das
 * Geheimnis oder Antworten des Anbieters aus, nur feste Fehlercodes.
 *
 * @internal
 */
final class FederationCheckCommand extends Command
{
    protected $signature = 'eduksx:anmeldung-pruefen {anbieter : Schlüssel des Anbieters unter eduksx.federation.providers}';

    protected $description = 'Anmeldung über OIDC prüfen: Einstellungen, Discovery, Schlüssel, Geheimnis';

    public function handle(Settings $settings): int
    {
        $argument = $this->argument('anbieter');
        $key = is_string($argument) ? $argument : '';
        if (! Federation::enabled()) {
            $this->error('Der Baustein ist aus: eduksx.federation.routes einschalten.');

            return self::FAILURE;
        }
        try {
            $mode = AuthMode::current();
        } catch (Throwable) {
            $mode = 'unbekannt (Datenbank nicht lesbar)';
        }
        $this->line('Anmeldemodus: '.$mode.'; Moduswechsel '.(Federation::accounts() instanceof ModeAccounts ? 'möglich' : 'nicht möglich (Resolver ohne ModeAccounts)').'.');
        try {
            foreach (EmergencyAccess::health() as [$status, $text]) {
                $status === 'ok' ? $this->line('Notfallkonten: '.$text) : $this->warn('Notfallkonten: '.$text);
            }
        } catch (Throwable) {
            $this->warn('Notfallkonten: Datenbank nicht lesbar.');
        }
        try {
            $provider = Federation::provider($key);
        } catch (InvalidArgumentException $e) {
            $this->error('Einstellungen ungültig: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($provider === null) {
            $this->error("Anbieter «{$key}» ist nicht eingerichtet.");

            return self::FAILURE;
        }
        $this->line("Anbieter {$provider->key} ({$provider->kind->value}), Aussteller {$provider->issuer}");

        try {
            Discovery::forget($provider);
            $metadata = Discovery::metadata($provider);
            $this->info('Discovery: in Ordnung.');
            $keys = Jwks::usable($provider, $metadata);
        } catch (FederationFailed $e) {
            $this->error('Anbieter nicht erreichbar oder Antwort ungültig ('.$e->reason.').');

            return self::FAILURE;
        }
        if ($keys === 0) {
            $this->error('Keine brauchbaren Signaturschlüssel (RS256 oder ES256).');

            return self::FAILURE;
        }
        $this->info("Schlüssel: {$keys} brauchbar.");
        $secret = $settings->get($provider->secretSetting());
        if (! is_string($secret) || $secret === '') {
            $this->error('Client-Geheimnis fehlt: Einstellung '.$provider->secretSetting().' setzen.');

            return self::FAILURE;
        }
        $this->info('Client-Geheimnis: gesetzt.');
        if ($metadata->endSessionEndpoint === null) {
            $this->warn('Der Anbieter nennt keine Abmeldeadresse: Abmelden beendet nur die Sitzung im Modul.');
        }
        if (FederatedSessions::enabled()) {
            if (! Schema::hasTable(FederatedSessions::TABLE)) {
                $this->error('Abmeldung vom Anbieter: Tabelle '.FederatedSessions::TABLE.' fehlt (vendor:publish --tag='.Federation::MIGRATIONS_TAG.', dann migrate).');

                return self::FAILURE;
            }
            if (! in_array(EndFederatedSession::class, app('router')->getMiddlewareGroups()['web'] ?? [], true)) {
                $this->error('Abmeldung vom Anbieter: Die Gruppe «web» enthält die Prüfung nicht (Middleware eduksx.federation.session).');

                return self::FAILURE;
            }
            $this->info('Abmeldung vom Anbieter: beim Anbieter eintragen: '.route('eduksx.federation.backchannel-logout', ['provider' => $provider->key]));
        }
        if (IdentServiceTokens::enabled() && $provider->key === config('eduksx.federation.ident_provider')) {
            $problem = IdentServiceTokens::misconfiguration();
            if ($problem !== null) {
                $this->error('Zugriffstoken von Diensten: '.$problem);

                return self::FAILURE;
            }
            $this->info('Zugriffstoken von Diensten: eingeschaltet.');
        }
        try {
            $label = LinkLabel::configured();
        } catch (InvalidArgumentException $e) {
            $this->error('Bezeichnung beim Verknüpfen (#455): '.$e->getMessage());

            return self::FAILURE;
        }
        if ($label !== null && LinkLabel::scope($provider) === null) {
            $this->warn('Bezeichnung beim Verknüpfen: wirkt nur beim Anbieter der Art «ident», den eduksx.federation.ident_provider nennt.');
        } elseif ($label !== null) {
            $this->info("Bezeichnung beim Verknüpfen: {$label}. Der Anbieter muss sie samt email_verified im ID-Token nennen (Zitadel: «User Info inside ID Token» der Anwendung).");
        }
        if ($provider->key === config('eduksx.federation.ident_provider') && ($linked = PlatformAssignments::linkedOperators()) > 0) {
            $this->warn("Betriebsrolle: {$linked} verknüpfte Konten haben sie nur lokal. Vor dem Eintragen von EDUKSX_IDENT_URL die Betriebsrolle in EduKSX-Ident vergeben, sonst fehlt sie ihnen sofort (#563).");
        }
        if ($provider->key === IdentAccountEvents::providerKey()) {
            $problem = IdentAccountEvents::misconfiguration();
            if ($problem !== null) {
                $this->error('Konten aus Ident (#184): '.$problem);

                return self::FAILURE;
            }
            $this->info('Konten aus Ident: Ereignisse gehen an das Kontomodell des Moduls.');
            if ($provider->isIdent()) {
                if (Federation::loginOnly() && (AccessState::connected() || Federation::fixedOrganization() !== null)) {
                    $this->error('«Nur Anmeldung» (eduksx.federation.login_only, OA5) verträgt sich weder mit eduksx.access_state.ident_url noch mit einer festen Organisation (Federation::organizationUsing()).');

                    return self::FAILURE;
                }
                if (! Federation::loginOnly() && AccessState::enabled() && ! AccessState::connected()) {
                    $this->error('Ohne eduksx.access_state.ident_url gilt keine Rolle aus Ident, und jede Anmeldung über Ident wird abgewiesen (OA5): Adresse eintragen oder eduksx.federation.login_only setzen.');

                    return self::FAILURE;
                }
                $this->line(Federation::loginOnly() ? 'Nur Anmeldung: Rollen aus Ident gelten nie, die Sitzung ist an keine Organisation gebunden.' : 'Anmeldung über Ident nur mit einer Rolle für dieses Modul.');
                $this->line('Passkey-Durchsetzung: '.PasskeyEnforcement::stage().'.');
                $setup = config('eduksx.federation.passkey_setup_url');
                if (PasskeyEnforcement::stage() !== 'off' && ! (is_string($setup) && str_starts_with($setup, 'https://'))) {
                    $this->warn('eduksx.federation.passkey_setup_url fehlt (nur https): Die Abweisung nennt keinen Link zur Einrichtung.');
                }
                if (PasskeyEnforcement::stage() === 'on' && ! $provider->secondFactor) {
                    $this->warn('second_factor ist aus, die Passkey-Durchsetzung ein: Alle Konten unter der Pflicht werden abgewiesen. second_factor einschalten oder die Durchsetzung ausdrücklich ausschalten (eduksx:passkey-durchsetzung off).');
                }
            }
            $hold = ClaimAuthority::holdMappingWarning();
            if ($hold !== null) {
                $this->warn($hold);
            }
            $this->line('Halt und eingeschränkte Bearbeitung mit Ident brauchen für das Dienst-Token des Moduls den Scope ident:access.staffing (E102).');
        }
        try {
            if (Federation::expectedOrganization($provider) !== null) {
                $this->info('Organisation: fest vorgegeben, andere werden abgewiesen (#439).');
            }
        } catch (FederationFailed) {
            $this->error('Organisation: Federation::organizationUsing() liefert keine gültige ID, oder der Anbieter ist nicht von der Art «ident».');

            return self::FAILURE;
        }
        $this->line('Jetzt im Browser anmelden: '.route('eduksx.federation.redirect', ['provider' => $provider->key]));

        return self::SUCCESS;
    }
}
