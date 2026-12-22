<?php

namespace EduKSX\Core\Federation;

use Closure;
use EduKSX\Core\Settings\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baustein «Federation»: Anmeldung über OIDC (docs/PLAN-OIDC-CLIENT-2026-12.md, KONZEPT-ANMELDUNG §2 und §4; #162).
 * Zusatzbereich: Vorgabe aus, das lokale Login bleibt Standard (AN1). Routen entstehen erst mit
 * `eduksx.federation.routes`; die Tabelle `identity_links` nur mit
 * `php artisan vendor:publish --tag=eduksx-federation-migrations`. Ohne Schalter ändert sich für Module nichts.
 *
 * Im Aufbau (Etappen 1 bis 5, #216 bis #220): Ablauf, Prüfung des ID-Tokens und Verknüpfung folgen.
 *
 * @experimental
 */
final class Federation
{
    /** Tabelle der Verknüpfungen Aussteller + Subjekt → Konto des Moduls. */
    public const TABLE = 'identity_links';

    /** Publish-Tag der Migration. */
    public const MIGRATIONS_TAG = 'eduksx-federation-migrations';

    /** Schlüssel des Anbieters der laufenden Sitzung (nur der Schlüssel, für das Abmelden). */
    public const SESSION_PROVIDER = 'eduksx.federation.provider';

    /**
     * Ergebnis «zweiter Faktor vom Anbieter belegt» der laufenden Sitzung (#353, Auflage R6): nur die Konto-ID, für die es
     * gilt, nie `acr`/`amr`. Gebunden an das Konto, damit eine andere Anmeldung in derselben Sitzung es nicht erbt.
     */
    public const SESSION_FACTOR = 'eduksx.federation.provider_factor';

    /** Schlüssel des allgemeinen Hinweises in der Sitzung (Flash) und des Fehlercodes in den Anfrage-Attributen. */
    public const FAILURE = 'eduksx_federation_error';

    /**
     * Schlüssel der Adresse in der Sitzung (Flash), unter der die Person beim Anmeldedienst einen Passkey einrichtet (PM8,
     * #396). Gesetzt neben dem Hinweis, wenn eine Anmeldung ohne Passkey abgewiesen wurde; das Modul zeigt sie als Link.
     */
    public const PASSKEY_SETUP = 'eduksx_passkey_setup_url';

    /**
     * Anbieter, bei dem die nächste Anmeldung dieser Sitzung neu beginnen muss (nur der Schlüssel, #396): Nach einer
     * Abweisung ohne Passkey bestünde beim Anmeldedienst sonst die Sitzung mit Passwort weiter, und jeder neue Versuch
     * scheiterte wieder.
     */
    public const SESSION_REAUTHENTICATE = 'eduksx.federation.reauthenticate';

    /** @var (Closure(Request, Identity): Response)|null */
    private static ?Closure $completer = null;

    private static ?AccountResolver $accounts = null;

    /** Kontomodell des Moduls einbinden (Entscheid D); dann übernimmt FederatedLogin die Anmeldung und Verknüpfung. */
    public static function accountsUsing(?AccountResolver $accounts): void
    {
        self::$accounts = $accounts;
    }

    public static function accounts(): ?AccountResolver
    {
        return self::$accounts;
    }

    /**
     * Eigener Abschluss nach geprüfter Identität statt FederatedLogin (selten nötig). Vorrang: completeUsing(), dann
     * FederatedLogin mit accountsUsing(); ohne beides wird die Anmeldung mit `not_configured` abgewiesen. Die Identity gehört nicht in die Sitzung: dort
     * steht nur die Konto-ID, nie `subject`, `sid` oder `amr` (Datenschutzprüfung Etappe 2 und 3).
     *
     * @param  (Closure(Request, Identity): Response)|null  $completer
     */
    public static function completeUsing(?Closure $completer): void
    {
        self::$completer = $completer;
    }

    /**
     * Geprüfte Identität übergeben; wirft FederationFailed, wenn nichts eingerichtet ist.
     *
     * @param  array<string, ?string>  $profile  freigegebene Profilangaben (#184 F2); nur FederatedLogin gibt sie an
     *                                           `ProfileSync` weiter, ein eigener Abschluss (completeUsing) erhält sie nicht
     */
    public static function complete(Request $request, Identity $identity, #[\SensitiveParameter] array $profile = []): Response
    {
        if (self::$completer !== null) {
            return (self::$completer)($request, $identity);
        }
        if (self::$accounts !== null) {
            return FederatedLogin::complete($request, $identity, self::$accounts, $profile);
        }

        throw FederationFailed::because('not_configured');
    }

    /**
     * Einstellungen der Client-Geheimnisse (Typ `secret`, verschlüsselt) je eingerichtetem Anbieter; Umgebungsvariable
     * `EDUKSX_FEDERATION_{ANBIETER}_SECRET` sperrt den Wert (ST5).
     */
    public static function register(Settings $settings): void
    {
        foreach (array_keys((array) config('eduksx.federation.providers', [])) as $key) {
            $key = (string) $key;
            $settings->define('federation.'.$key.'.client_secret', [
                'type' => 'secret',
                'label' => 'Client-Geheimnis '.$key,
                'group' => 'Anmeldung',
                'env' => 'EDUKSX_FEDERATION_'.strtoupper($key).'_SECRET',
            ]);
        }
    }

    /**
     * Hat der Anbieter bei der Anmeldung dieser Sitzung den zweiten Faktor belegt (#353)? Nur dann darf das Modul auf
     * seinen eigenen Faktor verzichten; sonst verlangt es ihn. Der Wert ist nicht «frisch»: für heikle Aktionen gilt
     * weiterhin Auth\StepUp (über den Anbieter mit `eduksx.federation.step-up`).
     */
    public static function providerFactor(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $for = $request->session()->get(self::SESSION_FACTOR);
        $guard = config('eduksx.federation.guard');
        $id = Auth::guard(is_string($guard) && $guard !== '' ? $guard : null)->id();

        return is_string($for) && $id !== null && hash_equals($for, (string) $id);
    }

    /** Ist der Baustein eingeschaltet (Routen unter `eduksx.federation.prefix`)? */
    public static function enabled(): bool
    {
        return (bool) config('eduksx.federation.routes', false);
    }

    /** Präfix der Routen ohne Schrägstriche (Vorgabe `anmelden/extern`, getrennt von `eduksx.auth.login_path`). */
    public static function prefix(): string
    {
        $prefix = trim((string) config('eduksx.federation.prefix', 'anmelden/extern'), '/');

        return $prefix === '' ? 'anmelden/extern' : $prefix;
    }

    /**
     * Alle eingerichteten Anbieter; wirft, wenn einer ungültig eingerichtet ist.
     *
     * @return array<string, Provider>
     */
    public static function providers(): array
    {
        $providers = [];
        foreach ((array) config('eduksx.federation.providers', []) as $key => $config) {
            if (! is_array($config)) {
                throw new InvalidArgumentException("Anbieter «{$key}»: Einstellungen fehlen.");
            }
            /** @var array<string, mixed> $config */
            $providers[(string) $key] = Provider::fromArray((string) $key, $config);
        }
        self::assertIdent(array_keys(array_filter($providers, fn (Provider $p): bool => $p->isIdent())));

        return $providers;
    }

    /** Einen Anbieter nach Schlüssel; null, wenn er nicht eingerichtet ist. */
    public static function provider(string $key): ?Provider
    {
        $config = ((array) config('eduksx.federation.providers', []))[$key] ?? null;
        if (! is_array($config)) {
            return null;
        }

        /** @var array<string, mixed> $config */
        $provider = Provider::fromArray($key, $config);
        if ($provider->isIdent()) {
            $idents = array_keys(array_filter((array) config('eduksx.federation.providers', []), fn ($c): bool => is_array($c) && ($c['kind'] ?? null) === ProviderKind::Ident->value));
            self::assertIdent(array_map('strval', $idents));
        }

        return $provider;
    }

    /**
     * Höchstens ein Anbieter der Art `ident`; nennt `eduksx.federation.ident_provider` einen Anbieter, ist es dieser
     * (#221). Sonst würden Ereignisse von Ident einem anderen Aussteller zugeordnet.
     *
     * @param  list<string>  $idents
     */
    private static function assertIdent(array $idents): void
    {
        if (count($idents) > 1) {
            throw new InvalidArgumentException('Höchstens ein Anbieter der Art ident: '.implode(', ', $idents).'.');
        }
        $configured = config('eduksx.federation.ident_provider');
        if ($idents !== [] && $configured !== null && $configured !== $idents[0]) {
            throw new InvalidArgumentException("eduksx.federation.ident_provider muss den Anbieter der Art ident nennen («{$idents[0]}»).");
        }
    }
}
