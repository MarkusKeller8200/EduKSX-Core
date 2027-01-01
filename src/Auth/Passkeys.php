<?php

namespace EduKSX\Core\Auth;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

/**
 * Passkeys (WebAuthn) zur Anmeldung, als zweiter Faktor und für Step-up (KONZEPT-ANMELDUNG §3a, PK1–PK8; Plan Core 86
 * Paket B; #351). Braucht die optionale Bibliothek `web-auth/webauthn-lib` (composer `suggest`) und die Tabelle
 * `auth_passkeys` (`php artisan vendor:publish --tag=eduksx-passkey-migrations`). Masken, Routen und Konten bleiben im
 * Modul; es ruft je Schritt zuerst die Optionen auf, gibt sie als JSON an den Browser
 * (`PublicKeyCredential.parseCreationOptionsFromJSON` bzw. `parseRequestOptionsFromJSON`) und reicht die Antwort
 * (`credential.toJSON()`) unverändert zurück.
 *
 * - Die Aufgabe (Challenge) liegt nur in der Sitzung, gilt einmal und höchstens 5 Minuten, für genau einen Schritt und
 *   ein Konto (PK6).
 * - Anmeldung ohne Passwort: keine Liste der Passkeys, Benutzerverifikation Pflicht; gilt dann als beide Faktoren (PK1).
 * - Zweiter Faktor und Step-up: Liste der Passkeys erst nach geprüftem Passwort bzw. in der Sitzung (PK6), ebenfalls
 *   nur mit Benutzerverifikation (PK1).
 * - Gespeichert wird nur die Feldliste aus PK2; AAGUID, Attestation und Browserkennung nie.
 * - Das Datum der letzten Nutzung gibt nur {@see forOwner()} heraus, nie eine Liste für die Benutzerverwaltung (PK4).
 * - Pflicht beim Löschen eines Kontos: {@see forgetAccount()} (PK7); `SecurityLog::forget()` ruft es ebenfalls auf.
 * - Einträge im Sicherheitsprotokoll mit fester Feldliste, nie Kennung, Benutzerkennung oder Bezeichnung des Passkeys
 *   (Auflage R12): `passkey.added`, `passkey.removed`, Anmeldung als `login.succeeded`/`login.failed` mit
 *   `method: passkey`, Step-up als `mfa.step_up`. Das Modul schreibt für diese Schritte keinen eigenen Eintrag.
 * - Die Einträge tragen die Organisation des Kontos (#529): `organization_id` des angemeldeten Kontos, sonst
 *   {@see OrganizationContext}. Vor der Anmeldung kennt nur das Modul die Organisation; es setzt sie in `$active` bei
 *   {@see login()} bzw. vor {@see verifySecondFactor()}. Ohne bekanntes Konto bleibt der Eintrag ohne Organisation.
 *
 * - Konto-IDs übergibt das Modul nur für das angemeldete Konto (bzw. nach geprüftem Passwort); {@see forOwner()},
 *   {@see rename()} und {@see remove()} sind Funktionen der Person selbst, nie der Benutzerverwaltung.
 * - Die Passkey-Routen des Modules sperren die Sitzung (`->block()`), damit zwei gleichzeitige Anfragen nicht dieselbe
 *   Aufgabe lesen.
 *
 * Konfiguration unter `eduksx.auth.passkeys`: `rp_id` (Vorgabe: Host von `app.url`), `rp_name` (Vorgabe: Name im
 * Steckbrief), `origins` (Vorgabe: Herkunft von `app.url`). Die Begrenzung der Versuche (Throttle) setzt das Modul an
 * seinen Routen.
 *
 * @experimental
 */
final class Passkeys
{
    /** @var (Closure(string): bool)|null */
    private static ?Closure $held = null;

    public const TABLE = 'auth_passkeys';

    public const SESSION = 'eduksx.passkeys.challenge';

    public const CHALLENGE_SECONDS = 300;

    /** Höchstlänge der Bezeichnung (PK4: kurz, kein Feld für Personendaten). */
    public const LABEL_MAX = 40;

    private const PURPOSES = ['register', 'login', 'second_factor', 'step_up', 'link'];

    /** @var (Closure(string): bool)|null */
    private static ?Closure $deviceBound = null;

    /** @var (Closure(string): bool)|null */
    private static ?Closure $confirmedOnly = null;

    /**
     * Konten, für die nur gerätegebundene Passkeys zulässig sind, zusätzlich zu `$deviceBoundOnly` (Lernende unter der Pflicht, PL5).
     *
     * @param  (Closure(string): bool)|null  $rule  erhält die Konto-ID
     *
     * @internal
     */
    public static function deviceBoundUsing(?Closure $rule): void
    {
        self::$deviceBound = $rule;
    }

    /**
     * Konten, deren erster Passkey nur nach der Bestätigung durch die Lehrperson entsteht (Lernende unter der Pflicht, PL10): Sonst liesse er
     * sich in der Frist mit dem Passwort allein auf der Seite «Passkey hinzufügen» einrichten.
     *
     * @param  (Closure(string): bool)|null  $rule  erhält die Konto-ID
     *
     * @internal
     */
    public static function confirmedOnlyUsing(?Closure $rule): void
    {
        self::$confirmedOnly = $rule;
    }

    /** Bibliothek installiert und Tabelle angelegt? */
    public static function available(): bool
    {
        return PasskeyCeremony::available() && Schema::hasTable(self::TABLE);
    }

    /**
     * Optionen zum Einrichten eines Passkeys für ein angemeldetes Konto. `$userName` und `$displayName` gehen nur an
     * das Gerät (Auswahl beim Anmelden), nicht in die Tabelle; bei synchronisierten Passkeys liegen sie beim Anbieter
     * der Plattform. Übergeben wird deshalb nur der Anmeldename, kein voller Name (Datenminimierung). Mit `$deviceBoundOnly` (Notfallkonten, NK3) wird ein
     * synchronisierbarer Passkey beim Speichern abgewiesen, ebenso immer einer, der die Person nicht geprüft hat (PK1):
     * Damit könnte sie sich später nicht anmelden.
     *
     * `$confirmed` setzt nur `Accounts\PasskeySetup` nach der Bestätigung durch die Lehrperson (PL10), nie das Modul.
     *
     * @return array<string, mixed> JSON für `parseCreationOptionsFromJSON`
     */
    public static function registrationOptions(Request $request, string $accountId, string $userName, ?string $displayName = null, bool $deviceBoundOnly = false, bool $confirmed = false): array
    {
        if (! $confirmed && self::$confirmedOnly !== null && (self::$confirmedOnly)($accountId)) {
            throw PasskeyFailed::because('confirmation_required');
        }
        $deviceBoundOnly = $deviceBoundOnly || (self::$deviceBound !== null && (self::$deviceBound)($accountId));
        $exclude = self::descriptors($accountId);
        $options = self::ceremony()->creationOptions(random_bytes(32), self::userHandle($accountId), $userName, $displayName ?? $userName, $exclude);
        self::remember($request, 'register', $accountId, $options, ['device_bound_only' => $deviceBoundOnly]);

        return self::decodeJson($options);
    }

    /**
     * Antwort auf `create()` prüfen und den Passkey speichern; Eintrag `passkey.added`.
     *
     * @return array{id: string, label: string, synced: bool, created_on: string, last_used_on: string|null}
     */
    public static function register(Request $request, string $accountId, string $response, string $label): array
    {
        $label = self::label($label);
        $challenge = self::take($request, 'register', $accountId);
        $checked = self::ceremony()->verifyRegistration($response, $challenge['options']);
        if ($challenge['device_bound_only'] && $checked['backup_eligible']) {
            throw PasskeyFailed::because('synced_not_allowed');
        }
        if (! $checked['user_verified']) {
            throw PasskeyFailed::because('user_verification');
        }
        $id = (string) Str::uuid7();
        $now = CarbonImmutable::now();
        try {
            DB::transaction(fn () => DB::table(self::TABLE)->insert([
                'id' => $id,
                'account_id' => $accountId,
                'user_handle' => $checked['user_handle'],
                'credential_id' => $checked['credential_id'],
                'public_key' => $checked['public_key'],
                'sign_count' => $checked['sign_count'],
                'transports' => $checked['transports'] === [] ? null : implode(',', $checked['transports']),
                'backup_eligible' => $checked['backup_eligible'],
                'label' => $label,
                'created_on' => $now->toDateString(),
                'last_used_on' => null,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw PasskeyFailed::because('already_registered');
        }
        self::log('passkey.added', $accountId, ['passkey' => $id, 'synced' => $checked['backup_eligible']]);

        return ['id' => $id, 'label' => $label, 'synced' => $checked['backup_eligible'], 'created_on' => $now->toDateString(), 'last_used_on' => null];
    }

    /**
     * Optionen zur Anmeldung ohne Passwort: keine Liste der Passkeys (PK6), Benutzerverifikation Pflicht (PK1).
     *
     * @return array<string, mixed>
     */
    public static function loginOptions(Request $request): array
    {
        $options = self::ceremony()->requestOptions(random_bytes(32), [], 'required');
        self::remember($request, 'login', null, $options);

        return self::decodeJson($options);
    }

    /**
     * Sperre des Core, die das Modul nicht kennt (Notausgang ohne Rückweg, AU4, #645); setzt der CoreServiceProvider.
     *
     * @internal
     *
     * @param  (Closure(string): bool)|null  $held  Konto-ID → lokal gesperrt?
     */
    public static function heldUsing(?Closure $held): void
    {
        self::$held = $held;
    }

    /**
     * Anmeldung ohne Passwort prüfen. Gibt die Konto-ID zurück; die Anmeldung gilt als beide Faktoren (PK1). `$active`
     * prüft, ob das Konto anmelden darf (aktiv, nicht gesperrt); sonst `login.failed` mit `reason: inactive` und keine
     * Bestätigung in der Sitzung. Kennt das Konto eine Organisation, setzt `$active` sie mit `OrganizationContext::set()`,
     * damit der Eintrag sie trägt; eine vorher gesetzte gilt dafür nicht. Danach meldet das Modul die Person an und erneuert die Sitzungs-ID. Eintrag
     * `login.succeeded` bzw. `login.failed` mit `method: passkey`.
     *
     * @param  Closure(string): bool  $active  erhält die Konto-ID
     */
    public static function login(Request $request, string $response, Closure $active): string
    {
        try {
            $challenge = self::take($request, 'login', null);
            $row = self::find($response);
            $checked = self::ceremony()->verifyAssertion($response, $challenge['options'], self::stored($row), false);
            if (! $checked['user_verified']) {
                throw PasskeyFailed::because('user_verification');
            }
        } catch (PasskeyFailed $e) {
            self::log('login.failed', null, ['method' => 'passkey', 'reason' => $e->reason]);
            throw $e;
        }
        self::used($row, $checked['sign_count']);
        // nicht die Organisation der vorher angemeldeten Person oder des Hosts übernehmen: nur `$active` kennt die des Kontos
        $before = OrganizationContext::current();
        OrganizationContext::set(null);
        if ((self::$held !== null && (self::$held)((string) $row->account_id)) || ! $active((string) $row->account_id)) {
            self::log('login.failed', (string) $row->account_id, ['method' => 'passkey', 'reason' => 'inactive']);
            OrganizationContext::set($before);
            throw PasskeyFailed::because('inactive');
        }
        self::log('login.succeeded', (string) $row->account_id, ['method' => 'passkey', 'factors' => 2]);
        SignInEnvironment::succeeded($request, (string) $row->account_id);
        if ($request->hasSession()) {
            StepUp::confirmed($request, passkey: true, accountId: (string) $row->account_id);
        }

        return (string) $row->account_id;
    }

    /**
     * Optionen für den zweiten Faktor nach geprüftem Passwort (PK6: erst jetzt die Liste der Passkeys des Kontos).
     *
     * @return array<string, mixed>
     */
    public static function secondFactorOptions(Request $request, string $accountId): array
    {
        return self::assertionOptions($request, 'second_factor', $accountId);
    }

    /**
     * Zweiten Faktor prüfen; Eintrag `login.succeeded` bzw. `login.failed` mit `method: passkey`, `step: second_factor`.
     * Auch hier ist die Benutzerverifikation Pflicht: ohne sie zählt ein Passkey nicht als zweiter Faktor (PK1).
     */
    public static function verifySecondFactor(Request $request, string $accountId, string $response): void
    {
        self::assertion($request, 'second_factor', $accountId, $response);
        self::log('login.succeeded', $accountId, ['method' => 'passkey', 'step' => 'second_factor', 'factors' => 2]);
        SignInEnvironment::succeeded($request, $accountId);
        if ($request->hasSession()) {
            StepUp::confirmed($request, passkey: true, accountId: $accountId);
        }
    }

    /**
     * Optionen für eine frische Bestätigung vor einer heiklen Aktion (Step-up, KONZEPT-ANMELDUNG §3 «Heikle Aktionen»).
     *
     * @return array<string, mixed>
     */
    public static function stepUpOptions(Request $request, Authenticatable $user): array
    {
        return self::assertionOptions($request, 'step_up', (string) $user->getAuthIdentifier());
    }

    /** Step-up mit Passkey: bei Erfolg `StepUp::confirmed()` und Eintrag `mfa.step_up` mit `method: passkey`. */
    public static function confirmStepUp(Request $request, Authenticatable $user, string $response): void
    {
        $accountId = (string) $user->getAuthIdentifier();
        self::assertion($request, 'step_up', $accountId, $response, $user);
        StepUp::confirmed($request, passkey: true, accountId: $accountId);
        self::log('mfa.step_up', $accountId, ['method' => 'passkey', 'step' => 'step_up'], $user);
    }

    /**
     * Optionen zum Bestätigen des eigenen Kontos beim Verknüpfen mit einem Anbieter (KONZEPT-ANMELDUNG §3d PP8, #424): wie bei
     * {@see loginOptions()} ohne Liste der Passkeys, damit nichts über bestehende Konten bekannt wird.
     *
     * @return array<string, mixed>
     */
    public static function linkOptions(Request $request): array
    {
        $options = self::ceremony()->requestOptions(random_bytes(32), [], 'required');
        self::remember($request, 'link', null, $options);

        return self::decodeJson($options);
    }

    /**
     * Konto zum Passkey, mit dem die Person das Verknüpfen bestätigt. Meldet nicht an und schreibt keinen Eintrag: Beides macht
     * `Federation\FederatedLogin`, erst wenn die Verknüpfung steht.
     *
     * @internal
     */
    public static function confirmLink(Request $request, string $response): string
    {
        $challenge = self::take($request, 'link', null);
        $row = self::find($response);
        $checked = self::ceremony()->verifyAssertion($response, $challenge['options'], self::stored($row), false);
        if (! $checked['user_verified']) {
            throw PasskeyFailed::because('user_verification');
        }
        self::used($row, $checked['sign_count']);

        return (string) $row->account_id;
    }

    /**
     * Passkeys eines Kontos für die Inhaberin oder den Inhaber selbst (PK4: mit Datum der letzten Nutzung). Nie in der
     * Benutzerverwaltung anzeigen; dort genügt {@see count()}.
     *
     * @return list<array{id: string, label: string, synced: bool, created_on: string, last_used_on: string|null}>
     */
    public static function forOwner(string $accountId): array
    {
        return array_values(self::query()->where('account_id', $accountId)->orderBy('created_on')->orderBy('id')
            ->get(['id', 'label', 'backup_eligible', 'created_on', 'last_used_on'])
            ->map(fn (stdClass $row) => [
                'id' => (string) $row->id,
                'label' => (string) $row->label,
                'synced' => (bool) $row->backup_eligible,
                'created_on' => CarbonImmutable::parse($row->created_on)->toDateString(),
                'last_used_on' => $row->last_used_on === null ? null : CarbonImmutable::parse($row->last_used_on)->toDateString(),
            ])->all());
    }

    /** Anzahl der Passkeys eines Kontos; mit `$deviceBoundOnly` nur gerätegebundene (Notfallkonten bereit, NK1/NK3). */
    public static function count(string $accountId, bool $deviceBoundOnly = false): int
    {
        return self::query()->where('account_id', $accountId)->when($deviceBoundOnly, fn ($q) => $q->where('backup_eligible', false))->count();
    }

    /**
     * Passkeys, mit denen sich die Person sicher anmelden kann (PP2): schon benutzt oder ab `$since` eingerichtet. Frühere Fassungen
     * nahmen auch Geräte ohne Benutzerverifikation an; ein solcher Passkey zählt nicht.
     */
    public static function countUsable(string $accountId, ?CarbonImmutable $since = null, bool $deviceBoundOnly = false): int
    {
        return self::query()->where('account_id', $accountId)->when($deviceBoundOnly, fn (Builder $q) => $q->where('backup_eligible', false))->where(fn (Builder $q) => $q->whereNotNull('last_used_on')
            ->when($since !== null, fn (Builder $q) => $q->orWhere('created_on', '>=', $since?->toDateString())))->count();
    }

    /** @internal Synchronisierte Passkeys eines Kontos entfernen (PL5) */
    public static function forgetSynced(string $accountId): int
    {
        return self::query()->where('account_id', $accountId)->where('backup_eligible', true)->delete();
    }

    /** Bezeichnung ändern (nur durch die Inhaberin bzw. den Inhaber; kein Eintrag im Protokoll, R12). */
    public static function rename(string $accountId, string $passkeyId, string $label): void
    {
        $label = self::label($label);
        if (self::query()->where('account_id', $accountId)->where('id', $passkeyId)->update(['label' => $label]) === 0) {
            throw PasskeyFailed::because('unknown_passkey');
        }
    }

    /**
     * Passkey entfernen; Eintrag `passkey.removed`. Hat das Konto Pflicht zum zweiten Faktor und ausser diesem Passkey
     * keinen weiteren Faktor (anderer Passkey oder TOTP, `$otherFactor` vom Modul), wird abgewiesen (PK7).
     */
    public static function remove(string $accountId, string $passkeyId, bool $secondFactorRequired = false, bool $otherFactor = false): void
    {
        DB::transaction(function () use ($accountId, $passkeyId, $secondFactorRequired, $otherFactor): void {
            $rows = self::query()->where('account_id', $accountId)->lockForUpdate()->pluck('id')->map(fn ($id) => (string) $id)->all();
            if (! in_array($passkeyId, $rows, true)) {
                throw PasskeyFailed::because('unknown_passkey');
            }
            if ($secondFactorRequired && ! $otherFactor && count($rows) === 1) {
                throw PasskeyFailed::because('last_factor');
            }
            self::query()->where('id', $passkeyId)->delete();
        });
        self::log('passkey.removed', $accountId, ['passkey' => $passkeyId]);
    }

    /**
     * Pflicht beim Löschen eines Kontos (PK7, Auflage R3): alle Passkeys entfernen. Gross-/Kleinschreibung egal, weil
     * `SecurityLog::forget()` die Kennung klein geschrieben weitergibt; beim Löschen lieber zu viel als zu wenig.
     */
    public static function forgetAccount(string $accountId): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            return 0;
        }

        return self::query()->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->delete();
    }

    /** Bezeichnung prüfen: 1 bis 40 Zeichen, ohne Steuerzeichen (PK4). */
    public static function label(string $label): string
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > self::LABEL_MAX || preg_match('/[\p{C}]/u', $label) === 1) {
            throw PasskeyFailed::because('label');
        }

        return $label;
    }

    /** @return array<string, mixed> */
    private static function assertionOptions(Request $request, string $purpose, string $accountId): array
    {
        $allow = self::descriptors($accountId);
        $options = self::ceremony()->requestOptions(random_bytes(32), $allow, 'required');
        self::remember($request, $purpose, $accountId, $options);

        return self::decodeJson($options);
    }

    private static function assertion(Request $request, string $purpose, string $accountId, string $response, ?Authenticatable $user = null): void
    {
        try {
            $challenge = self::take($request, $purpose, $accountId);
            $row = self::find($response);
            if ((string) $row->account_id !== $accountId) {
                throw PasskeyFailed::because('unknown_passkey');
            }
            $checked = self::ceremony()->verifyAssertion($response, $challenge['options'], self::stored($row), true);
            if (! $checked['user_verified']) {
                throw PasskeyFailed::because('user_verification');
            }
        } catch (PasskeyFailed $e) {
            self::log('login.failed', $accountId, ['method' => 'passkey', 'step' => $purpose, 'reason' => $e->reason], $user);
            throw $e;
        }
        self::used($row, $checked['sign_count']);
    }

    /** Gespeicherten Passkey zur Antwort; unbekannt wird abgewiesen, ohne zu verraten, ob ein Konto besteht. */
    private static function find(string $response): stdClass
    {
        $credentialId = self::ceremony()->credentialId($response);
        $row = $credentialId === null ? null : self::query()->where('credential_id', $credentialId)->first();
        if (! $row instanceof stdClass) {
            throw PasskeyFailed::because('unknown_passkey');
        }

        return $row;
    }

    /** @return array{credential_id: string, public_key: string, user_handle: string, sign_count: int, transports: list<string>, backup_eligible: bool} */
    private static function stored(stdClass $row): array
    {
        return [
            'credential_id' => (string) $row->credential_id,
            'public_key' => (string) $row->public_key,
            'user_handle' => (string) $row->user_handle,
            'sign_count' => (int) $row->sign_count,
            'transports' => self::transportList($row->transports),
            'backup_eligible' => (bool) $row->backup_eligible,
        ];
    }

    /** Zähler nachführen, Datum der letzten Nutzung nur als Tag (PK2). */
    private static function used(stdClass $row, int $signCount): void
    {
        self::query()->where('id', $row->id)->update(['last_used_on' => CarbonImmutable::now()->toDateString()]);
        // nur vorwärts: eine gleichzeitige Anmeldung mit höherem Zähler wird nicht überschrieben
        self::query()->where('id', $row->id)->where('sign_count', '<', $signCount)->update(['sign_count' => $signCount]);
    }

    /** Zufällige Benutzerkennung je Konto, für alle Passkeys gleich; nie die Konto-ID (PK2). */
    private static function userHandle(string $accountId): string
    {
        $existing = self::query()->where('account_id', $accountId)->value('user_handle');

        return is_string($existing) && $existing !== '' ? $existing : PasskeyCeremony::encode(random_bytes(32));
    }

    /** @param  array<string, bool>  $extra */
    private static function remember(Request $request, string $purpose, ?string $accountId, string $options, array $extra = []): void
    {
        $request->session()->put(self::SESSION, ['purpose' => $purpose, 'account' => $accountId, 'options' => $options, 'at' => now()->getTimestamp()] + $extra);
    }

    /**
     * Aufgabe aus der Sitzung holen und sofort verwerfen (einmal gültig, PK6).
     *
     * @return array{options: string, device_bound_only: bool}
     */
    private static function take(Request $request, string $purpose, ?string $accountId): array
    {
        if (! self::available()) {
            throw PasskeyFailed::because('unavailable');
        }
        $challenge = $request->hasSession() ? $request->session()->pull(self::SESSION) : null;
        if (! is_array($challenge) || ! in_array($purpose, self::PURPOSES, true) || ($challenge['purpose'] ?? null) !== $purpose
            || ($challenge['account'] ?? null) !== $accountId || ! is_string($challenge['options'] ?? null)
            || now()->getTimestamp() - (int) ($challenge['at'] ?? 0) > self::CHALLENGE_SECONDS) {
            throw PasskeyFailed::because('no_challenge');
        }

        return ['options' => $challenge['options'], 'device_bound_only' => (bool) ($challenge['device_bound_only'] ?? false)];
    }

    private static function ceremony(): PasskeyCeremony
    {
        if (! self::available()) {
            throw PasskeyFailed::because('unavailable');
        }
        $url = (string) config('app.url', 'http://localhost');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'localhost');
        $scheme = (string) (parse_url($url, PHP_URL_SCHEME) ?: 'https');
        $port = parse_url($url, PHP_URL_PORT);
        $origins = config('eduksx.auth.passkeys.origins');

        return new PasskeyCeremony(
            (string) (config('eduksx.auth.passkeys.rp_id') ?: $host),
            (string) (config('eduksx.auth.passkeys.rp_name') ?: config('eduksx.manifest.name') ?: 'EduKSX'),
            is_array($origins) && $origins !== [] ? array_values(array_map('strval', $origins)) : [$scheme.'://'.$host.($port ? ':'.$port : '')],
        );
    }

    /** @return list<array{id: string, transports: list<string>}> Passkeys des Kontos für exclude/allow */
    private static function descriptors(string $accountId): array
    {
        return array_values(array_map(fn (stdClass $row) => ['id' => (string) $row->credential_id, 'transports' => self::transportList($row->transports)],
            self::query()->where('account_id', $accountId)->get(['credential_id', 'transports'])->all()));
    }

    /** @return list<string> */
    private static function transportList(mixed $transports): array
    {
        return is_string($transports) && $transports !== '' ? PasskeyCeremony::transports(explode(',', $transports)) : [];
    }

    /** @return array<string, mixed> */
    private static function decodeJson(string $json): array
    {
        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    private static function query(): Builder
    {
        return DB::table(self::TABLE);
    }

    /** @param  array<string, mixed>  $details  feste Feldliste (R12): nie Kennung, Benutzerkennung oder Bezeichnung */
    private static function log(string $action, ?string $accountId, array $details, ?Authenticatable $user = null): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        LocalLogin::log($action, $accountId === null ? null : self::organization($accountId, $user),
            new Actor('user', $accountId !== null && Str::isUuid($accountId) ? $accountId : null), $details);
    }

    /**
     * Organisation des Kontos für den Eintrag (#529). Führt das angemeldete Konto selbst eine Organisation, gilt nur sie:
     * Ein Konto der Plattform (`organization_id` leer) landet nicht im Protokoll der Schule, die es gerade ansieht.
     */
    private static function organization(string $accountId, ?Authenticatable $user): ?string
    {
        $guard = config('eduksx.federation.guard');
        $user ??= Auth::guard(is_string($guard) && $guard !== '' ? $guard : null)->user();
        $organization = $user instanceof Model && (string) $user->getAuthIdentifier() === $accountId && array_key_exists('organization_id', $user->getAttributes())
            ? $user->getAttribute('organization_id')
            : OrganizationContext::current();

        return is_string($organization) && Str::isUuid($organization) ? $organization : null;
    }
}
