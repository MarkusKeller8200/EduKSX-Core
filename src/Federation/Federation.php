<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Settings\Settings;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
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
     * scheiterte wieder. Gesetzt auch nach einer nicht bestätigten Abmeldung (#518). Für jedes andere Ende der Sitzung siehe {@see OpenLogin} (#538). Bei Ident gilt der Vermerk, bis eine neue Anmeldung belegt ist (#518), auch über {@see invalidate()} hinweg.
     */
    public const SESSION_REAUTHENTICATE = 'eduksx.federation.reauthenticate';

    /**
     * Schlüssel der Adresse in der Sitzung (Flash) für «Mit einem anderen Konto anmelden» (#508). Gesetzt neben dem Hinweis, wenn die
     * Anmeldung geklappt hat, das Konto aber nicht für diese Anwendung gilt ({@see FederationFailed::refusesAccount()}); das Modul
     * zeigt sie auf der Anmeldeseite als Link. Nennt weder das Konto noch den Grund.
     */
    public const OTHER_ACCOUNT = 'eduksx_federation_other_account';

    /**
     * Anfrage-Attribut mit der Bezeichnung des Kontos beim Anbieter (#455), nur beim Rücksprung nach einem Verknüpfen und nur
     * mit `eduksx.federation.link_label`. Für einen eigenen Abschluss (completeUsing); FederatedLogin übernimmt sie selbst
     * ({@see FederatedLogin::pendingLabel()}). Gehört nie in Datenbank, Cache oder Protokoll.
     */
    public const LINK_LABEL = 'eduksx_federation_link_label';

    /** @var (Closure(Request, Identity, array<string, ?string>, ?ModuleAssignment): Response)|null */
    private static ?Closure $completer = null;

    private static ?AccountResolver $accounts = null;

    /** @var (Closure(): ?string)|null */
    private static ?Closure $organization = null;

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
     * Der Abschluss erhält zusätzlich die freigegebenen Profilangaben und die Zuweisung zum Modul wie {@see complete()} und
     * reicht beides nur an {@see FederatedLogin::complete()} weiter: Profilangaben speichert, protokolliert und wertet er nicht
     * aus, sonst fehlt die Prüfung der Zuweisung (#414). Legt er selbst Konten an, ruft er vorher in derselben Transaktion
     * {@see IdentityLinks::assertMayOpenAccount()} auf (#497). Wer sie nicht braucht, nimmt nur die ersten zwei Werte an.
     *
     * @param  (Closure(Request, Identity, array<string, ?string>, ?ModuleAssignment): Response)|null  $completer
     */
    public static function completeUsing(?Closure $completer): void
    {
        self::$completer = $completer;
    }

    /**
     * Modul mit fest zugeordneter Organisation, z. B. eine Instanz je Schule (#439): nennt ihre ID bei Ident. Jede Anmeldung
     * und jedes Verknüpfen über Ident fordert dann diese Organisation an. Nennt das Token eine andere oder keine, scheitert
     * die Anmeldung mit `organization_mismatch`, bevor ein Konto angelegt, verknüpft oder angemeldet wird, auch bei
     * bestehenden Konten und bei Personen nur mit Plattformrollen. Liefert die Funktion keine UUID, ist keine Anmeldung über
     * Ident möglich (`not_configured`). Andere Anbieter kennen keine Organisation; für sie gilt die Vorgabe nicht.
     *
     * Die Vorgabe gilt für neue Anmeldungen. Laufende Sitzungen bleiben bestehen: Nach dem Setzen oder Ändern beendet der
     * Betrieb alle Sitzungen.
     *
     *     Federation::organizationUsing(fn (): ?string => Einrichtung::aktuelle()?->ident_id);
     *
     * @param  (Closure(): ?string)|null  $organization
     */
    public static function organizationUsing(?Closure $organization): void
    {
        self::$organization = $organization;
    }

    /**
     * Fest hinterlegte Organisation dieser Installation ({@see organizationUsing()}) für Einträge ohne Token (Architektur AI10;
     * #472); null bei mehreren Organisationen je Installation oder ungültiger Angabe. Nie aus einem Token oder Konto abgeleitet.
     *
     * @internal
     */
    public static function fixedOrganization(): ?string
    {
        $fixed = self::$organization !== null ? rescue(self::$organization, null, false) : null;

        return is_string($fixed) && Str::isUuid($fixed) ? strtolower($fixed) : null;
    }

    /**
     * Organisation, für die eine Anmeldung bei diesem Anbieter gelten muss; null ohne Vorgabe.
     *
     * @param  string|null  $requested  vom Modul für diese Anmeldung gewählt
     *
     * @throws FederationFailed `not_configured` bei ungültiger Angabe oder falschem Anbieter, `organization_mismatch`, wenn
     *                          die Wahl der festen Organisation widerspricht
     *
     * @internal
     */
    public static function expectedOrganization(Provider $provider, ?string $requested = null): ?string
    {
        $ident = $provider->isIdent();
        $fixed = null;
        if (self::$organization !== null && ($ident || $provider->key === config('eduksx.federation.ident_provider'))) {
            $fixed = (self::$organization)();
            if (! $ident || ! is_string($fixed) || ! Str::isUuid($fixed)) {
                throw FederationFailed::because('not_configured');   // nur die Art `ident` kann die Organisation anfordern
            }
        }
        if ($requested !== null && (! $ident || ! Str::isUuid($requested))) {
            throw FederationFailed::because('not_configured');
        }
        if ($fixed !== null && $requested !== null && strtolower($fixed) !== strtolower($requested)) {
            throw FederationFailed::because('organization_mismatch');
        }
        $organizationId = $fixed ?? $requested;

        return $organizationId !== null ? strtolower($organizationId) : null;
    }

    /**
     * Geprüfte Identität übergeben; wirft FederationFailed, wenn nichts eingerichtet ist.
     *
     * @param  array<string, ?string>  $profile  freigegebene Profilangaben (#184 F2); nur FederatedLogin gibt sie an
     *                                           `ProfileSync` und `ProvisionsWithProfile` weiter, ein eigener Abschluss
     *                                           ({@see completeUsing()}) reicht sie dorthin durch
     * @param  ModuleAssignment|null  $assignment  Zuweisung zum Modul aus dem ID-Token von Ident (#414)
     */
    public static function complete(Request $request, Identity $identity, #[\SensitiveParameter] array $profile = [], ?ModuleAssignment $assignment = null): Response
    {
        if (self::$completer !== null) {
            return (self::$completer)($request, $identity, $profile, $assignment);
        }
        if (self::$accounts !== null) {
            return FederatedLogin::complete($request, $identity, self::$accounts, $profile, $assignment);
        }

        throw FederationFailed::because('not_configured');
    }

    /**
     * Installation «nur Anmeldung» (`eduksx.federation.login_only`, KONZEPT-ANMELDUNG OA4 c, OA5, #487): Ident dient allein dem
     * Anmelden und Verknüpfen bestehender Konten. Die Sitzung ist an keine Organisation gebunden, Rollen aus dem Token gelten nie, und
     * es entsteht nie ein Konto. Mit `$provider` nur, wenn er von der Art `ident` ist.
     */
    public static function loginOnly(?Provider $provider = null): bool
    {
        return config('eduksx.federation.login_only', false) === true && ($provider === null || $provider->isIdent());
    }

    /**
     * Konto-ID der angemeldeten Person im Guard der Anmeldung; null ohne Anmeldung.
     *
     * @internal
     */
    public static function currentAccount(): ?string
    {
        $guard = config('eduksx.federation.guard');
        $user = Auth::guard(is_string($guard) && $guard !== '' ? $guard : null)->user();

        return $user !== null ? (string) $user->getAuthIdentifier() : null;
    }

    /**
     * Anmeldung beim Anbieter aus eigenem Code des Moduls beginnen (Weiterleitung zum Anbieter), z. B. zum Verknüpfen aus
     * «Mein Konto». Mit `$freshLogin` verlangt Core dort immer eine neue Anmeldung (`prompt=login`, `max_age=0`) und
     * prüft beim Rücksprung `auth_time`; sonst scheitert die Anmeldung mit `login_not_fresh`. So wird auf einem
     * geteilten Gerät nie die noch offene Sitzung einer anderen Person verknüpft (#419). Die Angabe liegt in der Sitzung
     * und kommt nur vom Aufruf hier, nie aus der Adresse.
     *
     * Mit `$organizationId` gilt das Token für diese Organisation (#439), nur beim Anbieter der Art `ident`: für Personen mit
     * mehreren Organisationen, sobald Ident die Anforderung auswerten kann (Plan OIDC AM12; bis dahin abgewiesen). Kommt eine andere oder keine zurück, scheitert die
     * Anmeldung mit `organization_mismatch`; Erneuerung und Bestätigung behalten die Organisation. Die Auswahl zeigt das
     * Modul und schickt sie per POST: Laravel merkt sich GET-Adressen in der Sitzung, die UUID gehört nicht dorthin (Q7).
     * Ein Modul mit fester Organisation nutzt {@see organizationUsing()}.
     *
     * Mit `$linkLabel` fordert Core die Bezeichnung des Kontos beim Anbieter an, wenn `eduksx.federation.link_label` gesetzt ist
     * (#455): nur, wenn das Modul damit ein Verknüpfen beginnt, nie für eine gewöhnliche Anmeldung.
     * Verlangt immer eine neue Anmeldung, damit niemand die Adresse einer anderen, dort noch offenen Sitzung sieht.
     *
     * Mit `$chooseAccount` fragt der Anbieter, welches Konto gelten soll, statt eine offene Sitzung zu nehmen (`prompt=select_account`,
     * #508). Mit einer neuen Anmeldung entfällt die Angabe, dort wählt die Person das Konto ohnehin.
     *
     * Zum Verknüpfen des angemeldeten Kontos ist {@see startLink()} da.
     *
     * Wirft FederationFailed, wenn es den Anbieter nicht gibt oder er nicht erreichbar ist.
     */
    public static function start(Request $request, string $provider, bool $freshLogin = false, ?string $organizationId = null, bool $linkLabel = false, bool $chooseAccount = false): Response
    {
        // nach einer Abweisung ohne Passkey (#396) oder einer nicht bestätigten Abmeldung (#518) nicht die alte Sitzung weiterverwenden
        $again = $request->hasSession() && $request->session()->get(self::SESSION_REAUTHENTICATE) === $provider;
        if ($again && self::provider($provider)?->isIdent() !== true) {
            $request->session()->forget(self::SESSION_REAUTHENTICATE);   // nur Ident belegt eine neue Anmeldung sicher; sonst gilt der Vermerk einmal
        }

        return self::authorize($request, $provider, $freshLogin || $linkLabel || $again || OpenLogin::left($request, $provider), null, $organizationId, $linkLabel, $chooseAccount);
    }

    /**
     * Das angemeldete Konto mit einer Identität beim Anbieter verknüpfen, z. B. aus «Mein Konto» (#419). Verlangt immer
     * eine neue Anmeldung beim Anbieter. Core legt beim Rücksprung kein neues Konto an, meldet niemand anderen an und
     * lässt nur dieses Konto mit dem Passwort bestätigen. Gehört die Identität schon zu einem anderen Konto, scheitert der
     * Vorgang mit `already_linked`, nach einer Abmeldung oder einem Wechsel mit `subject_mismatch`. Einen eigenen Abschluss
     * (completeUsing) ruft Core dabei nicht auf; es braucht den `AccountResolver`.
     *
     * `$organizationId` wie bei {@see start()}, ebenfalls nur per POST.
     *
     * Wirft FederationFailed wie {@see start()} und mit `subject_mismatch`, wenn im Guard der Anmeldung niemand angemeldet ist.
     */
    public static function startLink(Request $request, string $provider, ?string $organizationId = null): Response
    {
        return self::authorize($request, $provider, true, self::currentAccount() ?? throw FederationFailed::because('subject_mismatch'), $organizationId, true);
    }

    /**
     * Rücksprung auswerten, ohne ein Konto zu suchen (#514): für Anwendungen ohne lokale Konten, z. B. das Portal von Ident. Prüft
     * dasselbe wie die Anmeldung über Core (`state`, Aussteller, PKCE, `nonce`, ID-Token, verlangte neue Anmeldung und Organisation) und
     * liefert Identität, Passkey-Beleg, Zeitpunkt der Anmeldung und ID-Token zum Abmelden. Begonnen wird mit
     * {@see AuthorizationRequest::start()}. Der Anbieter muss nicht in `eduksx.federation.providers`
     * stehen; dann legt die Anwendung die Einstellung für das Client-Geheimnis selbst an ({@see Provider::secretSetting()}).
     *
     * Ein Refresh-Token wird sofort widerrufen, auch nach einem Fehler. Konto, Sitzung, Sperren und Protokoll sind Sache der
     * Anwendung: Sie erneuert die Sitzungs-ID und entscheidet, ob diese Person hinein darf.
     *
     * @throws FederationFailed
     */
    public static function receive(Request $request, Provider $provider): ProviderLogin
    {
        $return = LoginReturn::open($request, $provider);
        try {
            [$identity, , $claims] = $return->evaluate();
            $return->assertRequestedOrganization($identity);
            if ($return->isStepUp() && ! $identity->freshFactor) {
                throw FederationFailed::because('login_not_fresh');
            }
            $at = is_numeric($claims['auth_time'] ?? null) ? (int) $claims['auth_time'] : 0;

            return new ProviderLogin($identity, ProviderFactor::passkey($provider, $claims), max(0, min($at, CarbonImmutable::now()->getTimestamp())),
                $return->isStepUp(), $claims, $return->tokens()->idToken ?? '');
        } finally {
            $refresh = $return->tokens()?->refreshToken;
            if ($refresh !== null) {
                TokenClient::revoke($provider, $refresh);
            }
        }
    }

    /**
     * Anmeldung beim Anbieter wiederholen, bevor ein bestehendes Konto bestätigt wird (#426): Beim ersten Mal galt nur eine schon offene
     * Sitzung beim Anbieter, allenfalls die einer anderen Person. Google kennt keine erzwungene Anmeldung (`prompt=login`); dort wählt
     * die Person das Konto ausdrücklich.
     *
     * @internal
     */
    public static function startConfirmation(Request $request, Identity $identity, ?string $organizationId): Response
    {
        $forced = self::provider($identity->provider)?->kind !== ProviderKind::Google;

        return self::authorize($request, $identity->provider, $forced, null, $organizationId, false, ! $forced, FederatedLogin::confirmationMark($identity));
    }

    private static function authorize(Request $request, string $provider, bool $freshLogin, ?string $linkFor, ?string $organizationId, bool $linkLabel, bool $chooseAccount = false, ?string $confirmFor = null): Response
    {
        $config = self::enabled() ? self::provider($provider) : null;
        if ($config === null) {
            throw FederationFailed::because('unknown_provider');
        }
        $organizationId = self::expectedOrganization($config, $organizationId);
        $url = AuthorizationRequest::start($request, $config, Discovery::metadata($config), route('eduksx.federation.callback', ['provider' => $config->key]), freshLogin: $freshLogin, linkFor: $linkFor, organizationId: $organizationId, linkLabel: $linkLabel, chooseAccount: $chooseAccount, confirmFor: $confirmFor);

        return redirect()->away($url)->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
    }

    /**
     * Sitzung im Modul verwerfen. Es bleibt nur der Vermerk, dass beim Anbieter noch eine fremde Sitzung offen sein kann
     * ({@see SESSION_REAUTHENTICATE}). Module mit eigener Abmeldung rufen das anstelle von `invalidate()` auf.
     */
    public static function invalidate(Session $session): void
    {
        $again = $session->get(self::SESSION_REAUTHENTICATE);
        $session->invalidate();
        $session->regenerateToken();
        if (is_string($again)) {
            $session->put(self::SESSION_REAUTHENTICATE, $again);
        }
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

    /**
     * Adressen der Anbieter für die Inhaltsregel `form-action` (#659): Formulare zum An- und Abmelden leiten dorthin weiter, und der Browser
     * prüft auch das Ziel der Umleitung. Massgebend ist der Aussteller; liegt die Anmeldeseite anderswo, nennt das Modul sie unter
     * `eduksx.security_headers.form_action`. Wirft nie: Die Kopfzeilen gelten für jede Antwort, auch bei ungültigen Einstellungen.
     *
     * @return list<string>
     *
     * @internal
     */
    public static function formTargets(): array
    {
        $targets = [];
        foreach (self::enabled() ? array_keys((array) config('eduksx.federation.providers', [])) : [] as $key) {
            try {
                $url = parse_url((string) self::provider((string) $key)?->issuer);
            } catch (InvalidArgumentException) {
                continue;   // die Anmeldung weist den Anbieter ab
            }
            if (is_array($url) && isset($url['host'])) {
                $targets[] = 'https://'.strtolower($url['host']).(isset($url['port']) ? ':'.$url['port'] : '');
            }
        }

        return array_values(array_unique($targets));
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
