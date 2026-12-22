<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Jwks;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Settings\Settings;
use Illuminate\Console\Command;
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
        if ($provider->key === IdentAccountEvents::providerKey()) {
            $problem = IdentAccountEvents::misconfiguration();
            if ($problem !== null) {
                $this->error('Konten aus Ident (#184): '.$problem);

                return self::FAILURE;
            }
            $this->info('Konten aus Ident: Ereignisse gehen an das Kontomodell des Moduls.');
            if ($provider->isIdent()) {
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
        $this->line('Jetzt im Browser anmelden: '.route('eduksx.federation.redirect', ['provider' => $provider->key]));

        return self::SUCCESS;
    }
}
