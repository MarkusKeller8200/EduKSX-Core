<?php

namespace EduKSX\Core\Accounts;

use Closure;
use EduKSX\Core\Access\RoleRequests;
use EduKSX\Core\Auth\AllowedDomains;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Spam\SpamGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Registrierung mit Einladung und Freigabe (#354, KONZEPT-ANMELDUNG §3b, AN9, RG1–RG10). Stufe je Modul über die
 * Einstellung `auth.registration`: `off` (Vorgabe), `invitation`, `approval`, `open`.
 *
 * - **Einladung** (RG1): `invite()` mit dem Recht `accounts.invite`, Rolle aus der Liste des Moduls. Eine Rolle mit
 *   Vier-Augen-Pflicht ({@see RoleRequests::requiresRequest()}) geht erst hinaus, wenn eine zweite Person mit
 *   `accounts.approve` sie bestätigt (`approve()`). Link einmal gültig, 7 Tage (höchstens 14).
 * - **Selbstregistrierung** (RG2): `register()` antwortet immer gleich und prüft alles Weitere im Hintergrund
 *   ({@see ProcessRegistration}); danach Opt-in über `confirm()` (24 Stunden).
 * - **Freigabe** (RG3): in der Stufe `approval` über `approve()` mit Rolle oder `reject()` (neutrale Mail, keine Sperre).
 * - **Konto erst bei der Annahme** (RG4): `accept()` legt es über {@see AccountProvisioning} an; das Passwort setzt das
 *   Modul im Rückruf. Vorher liegt kein Geheimnis vor.
 * - **Löschung** (RG6): Abschluss leert Adresse, Name und beide Hashes; unbestätigte Anfragen verschwinden mit dem
 *   Verfall ganz, die übrigen Zeilen nach `retention_days` (30). `prune()` läuft stündlich.
 *
 * Fehler kommen als ValidationException mit deutscher Meldung. Ungültige, verbrauchte und abgelaufene Links haben
 * dieselbe Meldung.
 *
 * @experimental
 */
final class AccountRequests
{
    public const SETTING = 'auth.registration';

    public const MODES = ['off', 'invitation', 'approval', 'open'];

    public const PRIVACY_NOTICE = 'auth.privacy_notice_version';

    private const LINK_INVALID = 'Der Link ist ungültig oder abgelaufen.';

    private const NO_RIGHT = 'Für diesen Schritt fehlt das Recht.';

    public function __construct(private readonly AccountProvisioning $accounts) {}

    /**
     * Einstellungen (RG1–RG4, RG8): Stufe, Version des Datenschutzhinweises und Fristen.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            self::SETTING => ['type' => 'choice', 'label' => 'Registrierung', 'default' => 'off', 'group' => 'auth',
                'options' => ['off' => 'aus', 'invitation' => 'nur Einladung', 'approval' => 'Selbstregistrierung mit Freigabe', 'open' => 'Selbstregistrierung ohne Freigabe'],
                'hint' => 'Wirkt erst mit hinterlegter Version des Datenschutzhinweises. Einladungen sind in jeder Stufe ausser «aus» möglich.'],
            self::PRIVACY_NOTICE => ['type' => 'text', 'label' => 'Version des Datenschutzhinweises', 'default' => '', 'group' => 'auth',
                'pattern' => '/^[A-Za-z0-9._-]{1,20}$/', 'pattern_hint' => 'z. B. 2026-12 oder 1.2 (höchstens 20 Zeichen)'],
            'auth.invitation_days' => ['type' => 'int', 'label' => 'Einladung gültig', 'default' => 7, 'min' => 1, 'max' => 14, 'unit' => 'Tage', 'group' => 'auth'],
            'auth.registration_confirm_hours' => ['type' => 'int', 'label' => 'Bestätigungslink der Registrierung gültig', 'default' => 24, 'min' => 1, 'max' => 24, 'unit' => 'Stunden', 'group' => 'auth'],
            'auth.activation_hours' => ['type' => 'int', 'label' => 'Aktivierungslink gültig', 'default' => 72, 'min' => 1, 'max' => 72, 'unit' => 'Stunden', 'group' => 'auth'],
            'auth.approval_days' => ['type' => 'int', 'label' => 'Offene Freigabe verfällt nach', 'default' => 30, 'min' => 1, 'max' => 30, 'unit' => 'Tage', 'group' => 'auth'],
        ];
    }

    public static function registerSettings(Settings $settings): void
    {
        foreach (self::definitions() as $key => $definition) {
            $settings->define($key, $definition);
        }
    }

    public static function installed(): bool
    {
        return rescue(fn (): bool => Schema::hasTable(self::table()), false, false);
    }

    /** Geltende Stufe; ohne Datenschutzhinweis (RG8) oder ohne Tabelle immer `off`. */
    public static function mode(): string
    {
        $settings = app(Settings::class);
        if (! array_key_exists(self::SETTING, $settings->definitions()) || ! self::installed()) {
            return 'off';
        }
        $mode = $settings->string(self::SETTING);
        if (! in_array($mode, self::MODES, true) || self::privacyNoticeVersion() === '') {
            return 'off';
        }
        // gleiche Antwortzeit nur mit echter Warteschlange (RG7): mit `sync` bleibt nur die Einladung
        if (in_array($mode, ['approval', 'open'], true) && ! self::asyncQueue()) {
            return 'invitation';
        }

        return $mode;
    }

    /** Läuft die Warteschlange getrennt von der Anfrage? `allow_sync_queue` nur für Tests. */
    public static function asyncQueue(): bool
    {
        $connection = (string) config('queue.default', 'sync');

        return config('queue.connections.'.$connection.'.driver', $connection) !== 'sync'
            || (bool) config('eduksx.account_requests.allow_sync_queue', false);
    }

    public static function privacyNoticeVersion(): string
    {
        $settings = app(Settings::class);

        return array_key_exists(self::PRIVACY_NOTICE, $settings->definitions()) ? trim($settings->string(self::PRIVACY_NOTICE)) : '';
    }

    /**
     * Einladen (RG1, RG7, RG9). Antwort für die einladende Person, nur innerhalb ihrer Organisation: `sent`
     * (Mail unterwegs), `pending_approval` (wartet auf die zweite Person), `exists` (Konto in der eigenen Organisation),
     * `open` (Anfrage schon offen).
     *
     * @param  list<string>  $scopes  Geltungsbereiche der Rolle, wie das Modul sie führt
     */
    public function invite(Authenticatable $actor, string $email, string $role, array $scopes = []): string
    {
        if (self::mode() === 'off') {
            $this->deny('email', 'Einladungen sind ausgeschaltet.');
        }
        $this->assertActor($actor, AccountRights::INVITE);
        $organizationId = $this->accounts->organizationId($actor);
        $email = $this->normalizeEmail($email);
        $this->assertRole($role, $organizationId, 'role');

        $this->limit('invite-actor', $this->id($actor), 'invitations_per_actor', 'email');
        $this->limit('invite-org', $organizationId ?? 'platform', 'invitations_per_organization', 'email');
        $this->limit('invite-address', $this->emailHash($email), 'invitations_per_address', 'email');

        if ($this->accounts->exists($email, $organizationId)) {
            return 'exists';
        }
        self::expireOverdue();
        $fourEyes = RoleRequests::requiresRequest($role);
        $request = new AccountRequest;
        $request->forceFill([
            'organization_id' => $organizationId,
            'kind' => AccountRequest::INVITATION,
            'status' => $fourEyes ? 'pending_approval' : 'invited',
            'email' => $email,
            'email_hash' => $this->emailHash($email),
            'role' => $role,
            'scopes' => $scopes,
            'requested_by_id' => $this->id($actor),
            'expires_at' => $fourEyes ? now()->addDays($this->setting('auth.approval_days', 30, 30)) : now()->addDays($this->invitationDays()),
        ]);
        $token = $fourEyes ? null : $this->newToken($request);
        try {
            DB::transaction(fn () => $request->save());
        } catch (UniqueConstraintViolationException) {
            return 'open';
        }
        $this->log('accounts.invited', $request, $actor, ['role' => $role, 'approval' => $fourEyes]);
        if ($token !== null) {
            $this->send($email, 'invitation', $token, $this->invitationDays() * 24);
        }

        return $fourEyes ? 'pending_approval' : 'sent';
    }

    /**
     * Selbstregistrierung (RG2, RG7): Spam-Schutz und Begrenzung sofort, alles Weitere im Hintergrund. Die Antwort ist
     * in jedem Fall dieselbe (kein Rückgabewert); Fehler nur bei Spam, falscher Form oder ausgeschalteter Stufe.
     */
    public function register(Request $request, string $email, ?string $displayName = null, ?string $organizationId = null): void
    {
        if (! in_array(self::mode(), ['approval', 'open'], true)) {
            $this->deny('email', 'Die Registrierung ist nicht offen.');
        }
        if (SpamGuard::active() === 'none') {
            $this->deny('form', 'Die Registrierung braucht einen Spam-Schutz.');   // RG2: Pflicht
        }
        SpamGuard::check($request);
        $email = $this->normalizeEmail($email);
        $displayName = $this->normalizeName($displayName);
        if ($organizationId !== null && ! Str::isUuid($organizationId)) {
            $this->deny('organization_id', 'Die Organisation ist ungültig.');
        }
        // Begrenzung je Adresse und je Herkunft: über der Grenze still verwerfen, die Antwort bleibt gleich (RG7)
        $address = $this->hit('register-address', $this->emailHash($email), 'registrations_per_address');
        $origin = $this->hit('register-origin', (string) $request->ip(), 'registrations_per_origin');
        if (! $address || ! $origin) {
            return;
        }
        ProcessRegistration::dispatch($email, $displayName, $organizationId);
    }

    /**
     * Im Hintergrund (ProcessRegistration): Anfrage anlegen und Bestätigungslink senden, sofern die Domäne erlaubt ist,
     * kein Konto besteht und keine Anfrage offen ist. Sonst geschieht nichts (keine Mail, kein Eintrag).
     *
     * @internal
     */
    public function createRegistration(string $email, ?string $displayName, ?string $organizationId): void
    {
        if (! in_array(self::mode(), ['approval', 'open'], true) || ! AllowedDomains::allows($email)) {
            return;
        }
        if (! $this->accounts->acceptsRegistration($organizationId) || $this->accounts->exists($email, $organizationId)) {
            return;
        }
        self::expireOverdue();
        $hours = $this->setting('auth.registration_confirm_hours', 24, 24);
        $request = new AccountRequest;
        $request->forceFill([
            'organization_id' => $organizationId,
            'kind' => AccountRequest::REGISTRATION,
            'status' => 'unconfirmed',
            'email' => $email,
            'email_hash' => $this->emailHash($email),
            'display_name' => config('eduksx.account_requests.display_name', false) ? $displayName : null,
            'privacy_notice_version' => self::privacyNoticeVersion(),
            'expires_at' => now()->addHours($hours),
        ]);
        $token = $this->newToken($request);
        try {
            DB::transaction(fn () => $request->save());
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $this->send($email, 'confirm', $token, $hours);
    }

    /**
     * Opt-in bestätigen (RG2). Stufe `approval`: die Anfrage wartet auf die Freigabe, Rückgabe null. Stufe `open`:
     * Rückgabe ist der Aktivierungslink-Token (72 Stunden ab Opt-in, RG4), mit dem das Modul direkt zur Aktivierung
     * weiterleitet; es geht keine zweite Mail hinaus.
     */
    public function confirm(#[\SensitiveParameter] string $token): ?string
    {
        $mode = self::mode();
        if (! in_array($mode, ['approval', 'open'], true)) {
            $this->deny('token', self::LINK_INVALID);
        }

        return DB::transaction(function () use ($token, $mode): ?string {
            $request = $this->byToken($token, 'unconfirmed');
            if ($mode === 'approval') {
                $request->forceFill(['status' => 'pending_approval', 'token_hash' => null,
                    'expires_at' => now()->addDays($this->setting('auth.approval_days', 30, 30))])->save();

                return null;
            }
            $lowest = $this->accounts->lowestRole($request->organization_id);
            if (! in_array($lowest, $this->accounts->assignableRoles($request->organization_id), true) || RoleRequests::requiresRequest($lowest)) {
                throw new LogicException('AccountProvisioning::lowestRole() muss eine vergebbare Rolle ohne Vier-Augen-Pflicht liefern (RG4).');
            }
            $request->forceFill(['status' => 'invited', 'role' => $lowest,
                'expires_at' => now()->addHours($this->activationHours())]);
            $next = $this->newToken($request);
            $request->save();

            return $next;
        });
    }

    /**
     * Offene Anfragen der eigenen Organisation für die Freigabe (RG3, RG9): wartend auf Freigabe bzw. auf die zweite
     * Person und verschickte Einladungen. Ohne Organisation nur Anfragen der Plattform (R10). Wer nur einladen darf,
     * sieht nur die eigenen Einladungen.
     *
     * @return Collection<int, AccountRequest>
     */
    public function open(Authenticatable $actor): Collection
    {
        $this->assertActor($actor, AccountRights::APPROVE, AccountRights::INVITE);
        $organizationId = $this->accounts->organizationId($actor);
        $approver = $this->allows($actor, AccountRights::APPROVE);

        return AccountRequest::query()
            ->when($organizationId === null, fn ($q) => $q->whereNull('organization_id'), fn ($q) => $q->where('organization_id', $organizationId))
            // ohne Freigaberecht nur die eigenen Einladungen (Datenminimierung)
            ->when(! $approver, fn ($q) => $q->where('kind', AccountRequest::INVITATION)->where('requested_by_id', $this->id($actor)))
            ->whereIn('status', ['pending_approval', 'invited'])
            ->where('expires_at', '>', now())
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Freigeben (RG3) bzw. Einladung mit Vier-Augen-Pflicht bestätigen (RG1). Bei der Registrierung legt die
     * freigebende Person die Rolle fest; eine Rolle mit Vier-Augen-Pflicht geht dort nicht (danach über einen
     * Rollenantrag). Heikle Aktion: Das Modul schützt die Route mit `eduksx.step-up`.
     *
     * @param  list<string>|null  $scopes
     */
    public function approve(Authenticatable $actor, AccountRequest $request, ?string $role = null, ?array $scopes = null): AccountRequest
    {
        if (self::mode() === 'off') {
            $this->deny('request', 'Die Registrierung ist ausgeschaltet.');
        }
        $this->assertActor($actor, AccountRights::APPROVE);

        /** @var array{0: AccountRequest, 1: array{0: string, 1: string}} $approved */
        $approved = DB::transaction(function () use ($actor, $request, $role, $scopes): array {
            $locked = $this->lockOpen($actor, $request, 'pending_approval');
            if ($locked->kind === AccountRequest::INVITATION) {
                if ($locked->requested_by_id === $this->id($actor)) {
                    $this->deny('request', 'Die Bestätigung muss eine zweite Person geben, nicht die einladende.');
                }
                $role = (string) $locked->role;
                $scopes = null;   // Rolle und Geltungsbereiche der Einladung bleiben (Vier-Augen-Prinzip)
                $this->assertRole($role, $locked->organization_id, 'role');
            } else {
                if ($role === null) {
                    $this->deny('role', 'Bitte eine Rolle wählen.');
                }
                $this->assertRole($role, $locked->organization_id, 'role');
                if (RoleRequests::requiresRequest($role)) {
                    $this->deny('role', 'Diese Rolle wird nach der Aktivierung über einen Rollenantrag vergeben.');
                }
            }
            $locked->forceFill([
                'status' => 'invited',
                'role' => $role,
                'scopes' => $scopes !== null ? $scopes : $locked->scopes,
                'decided_by_id' => $this->id($actor),
                'decided_at' => now(),
                'expires_at' => $locked->kind === AccountRequest::INVITATION ? now()->addDays($this->invitationDays()) : now()->addHours($this->activationHours()),
            ]);
            $token = $this->newToken($locked);
            $locked->save();

            return [$locked, [(string) $locked->email, $token]];
        });
        [$locked, $mail] = $approved;
        $this->log('accounts.request_approved', $locked, $actor, ['kind' => $locked->kind, 'role' => (string) $locked->role]);
        $invitation = $locked->kind === AccountRequest::INVITATION;
        $this->send($mail[0], $invitation ? 'invitation' : 'activation', $mail[1], $invitation ? $this->invitationDays() * 24 : $this->activationHours());

        return $locked;
    }

    /** Ablehnen (RG3, Q8): neutrale Mail ohne Begründung, Angaben sofort gelöscht, keine Sperre. */
    public function reject(Authenticatable $actor, AccountRequest $request): void
    {
        $this->assertActor($actor, AccountRights::APPROVE);
        /** @var array{0: AccountRequest, 1: string, 2: bool} $rejected */
        $rejected = DB::transaction(function () use ($actor, $request): array {
            $locked = $this->lockOpen($actor, $request, 'pending_approval');
            if ($locked->kind === AccountRequest::INVITATION && $locked->requested_by_id === $this->id($actor)) {
                $this->deny('request', 'Die eigene Einladung bitte widerrufen.');
            }
            $email = (string) $locked->email;
            $this->close($locked, 'rejected', $actor);

            // Eine Einladung, die nie hinausging, kennt die eingeladene Person nicht: keine Mail
            return [$locked, $email, $locked->kind === AccountRequest::REGISTRATION];
        });
        [$locked, $email, $notify] = $rejected;
        $this->log('accounts.request_rejected', $locked, $actor, ['kind' => $locked->kind]);
        if ($notify) {
            $this->send($email, 'rejected');
        }
    }

    /** Widerrufen: offene Einladung durch die einladende Person oder eine Person mit `accounts.approve` (RG6). */
    public function revoke(Authenticatable $actor, AccountRequest $request): void
    {
        $this->assertActor($actor, AccountRights::INVITE, AccountRights::APPROVE);
        $locked = DB::transaction(function () use ($actor, $request): AccountRequest {
            $locked = $this->lockOpen($actor, $request, null);
            $own = $locked->requested_by_id === $this->id($actor) && $this->allows($actor, AccountRights::INVITE);
            if (! $own && ! $this->allows($actor, AccountRights::APPROVE)) {
                $this->deny('request', self::NO_RIGHT);
            }
            $this->close($locked, 'revoked', $actor);

            return $locked;
        });
        $this->log('accounts.request_revoked', $locked, $actor, ['kind' => $locked->kind]);
    }

    /**
     * Gültigen Aktivierungs- bzw. Einladungslink ansehen, ohne ihn zu verbrauchen (Seite «Passwort wählen»). Gibt nur
     * Art, Organisation, Rolle und die Version des Datenschutzhinweises zurück (RG8), sonst null.
     *
     * @return array{kind: string, organization_id: string|null, role: string|null, privacy_notice_version: string}|null
     */
    public function inspect(#[\SensitiveParameter] string $token): ?array
    {
        if (self::mode() === 'off') {
            return null;
        }
        $request = AccountRequest::query()->where('token_hash', $this->tokenHash($token))->where('status', 'invited')->first();
        if (! $request instanceof AccountRequest || ! $request->isOpen()) {
            return null;
        }

        return ['kind' => $request->kind, 'organization_id' => $request->organization_id, 'role' => $request->role,
            'privacy_notice_version' => $request->privacy_notice_version ?? self::privacyNoticeVersion()];
    }

    /**
     * Einladung annehmen bzw. Konto aktivieren (RG4, RG8). In einer Transaktion: Link prüfen und verbrauchen, Konto
     * über {@see AccountProvisioning::create()} anlegen, Rückruf des Moduls (Passwort setzen), Angaben löschen.
     *
     * @param  (Closure(Authenticatable): void)|null  $complete  z. B. Passwort setzen; Ausnahme = nichts geschieht
     */
    public function accept(#[\SensitiveParameter] string $token, ?Closure $complete = null): Authenticatable
    {
        if (self::mode() === 'off') {
            $this->deny('token', self::LINK_INVALID);
        }
        $failed = null;
        /** @var array{0: AccountRequest, 1: Authenticatable}|null $result */
        $result = DB::transaction(function () use ($token, $complete, &$failed): ?array {
            $request = $this->byToken($token, 'invited');
            $version = $request->kind === AccountRequest::INVITATION ? self::privacyNoticeVersion() : (string) $request->privacy_notice_version;
            $account = $this->accounts->create(new NewAccount(
                $request->kind, (string) $request->email, $request->display_name, (string) $request->role,
                $request->scopes ?? [], $request->organization_id, $version,
                $request->requested_by_id, $request->decided_by_id,
            ));
            if ($account === null) {
                $this->close($request, 'revoked', null);
                $failed = $request;

                return null;
            }
            if ($complete !== null) {
                $complete($account);
            }
            $request->forceFill(['privacy_notice_version' => $version]);
            $this->close($request, 'accepted', null);

            return [$request, $account];
        });
        if ($result === null) {
            /** @var AccountRequest $failed */
            $this->log('accounts.request_revoked', $failed, null, ['kind' => $failed->kind, 'cause' => 'account_unavailable'], 'failed');
            $this->deny('token', self::LINK_INVALID);
        }
        [$request, $account] = $result;
        $this->log('accounts.created', $request, null, ['kind' => $request->kind, 'role' => (string) $request->role], 'ok', $this->id($account));

        return $account;
    }

    /**
     * Verfallene Anfragen abschliessen (RG6): unbestätigte ganz löschen, übrige leeren und als `expired` festhalten.
     *
     * @return int Anzahl
     */
    public static function expireOverdue(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $count = AccountRequest::query()->where('status', 'unconfirmed')->where('expires_at', '<=', now())->delete();
        $ids = AccountRequest::query()->whereIn('status', ['pending_approval', 'invited'])->where('expires_at', '<=', now())->pluck('id');
        foreach ($ids as $id) {
            // je Zeile gesperrt und neu geprüft: ein paralleler Schritt (Freigabe, zweiter Lauf) gewinnt
            $expired = DB::transaction(function () use ($id): ?AccountRequest {
                $request = AccountRequest::query()->lockForUpdate()->find($id);
                if (! $request instanceof AccountRequest || ! in_array($request->status, ['pending_approval', 'invited'], true) || $request->expires_at->isFuture()) {
                    return null;
                }
                self::clear($request, 'expired');
                $request->save();

                return $request;
            });
            if ($expired instanceof AccountRequest) {
                self::record('accounts.request_expired', $expired, null, ['kind' => $expired->kind]);
                $count++;
            }
        }

        return $count;
    }

    /** Abgeschlossene Zeilen ohne Personendaten nach `retention_days` (30) löschen (RG6). */
    public static function prune(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $days = max(1, min(30, (int) config('eduksx.account_requests.retention_days', 30)));

        return AccountRequest::query()->whereIn('status', AccountRequest::CLOSED)->where('updated_at', '<', now()->subDays($days))->delete();
    }

    /** Konto gelöscht: Verweise auf handelnde Konten entfernen (R7). */
    public static function forgetAccount(string $accountId): int
    {
        if ($accountId === '' || ! self::installed()) {
            return 0;
        }
        $id = strtolower($accountId);

        return AccountRequest::query()->whereRaw('lower(cast(requested_by_id as text)) = ?', [$id])->update(['requested_by_id' => null])
            + AccountRequest::query()->whereRaw('lower(cast(decided_by_id as text)) = ?', [$id])->update(['decided_by_id' => null]);
    }

    public static function table(): string
    {
        return (string) config('eduksx.account_requests.table', 'account_requests');
    }

    private function byToken(string $token, string $status): AccountRequest
    {
        $request = $token === '' ? null : AccountRequest::query()->where('token_hash', $this->tokenHash($token))->lockForUpdate()->first();
        if (! $request instanceof AccountRequest || $request->status !== $status || ! $request->isOpen()) {
            $this->deny('token', self::LINK_INVALID);
        }

        return $request;
    }

    /** Anfrage neu lesen, sperren und prüfen: offen, nicht verfallen, gleiche Organisation (RG9). */
    private function lockOpen(Authenticatable $actor, AccountRequest $request, ?string $status): AccountRequest
    {
        $locked = AccountRequest::query()->lockForUpdate()->find($request->id);
        if (! $locked instanceof AccountRequest || $locked->organization_id !== $this->accounts->organizationId($actor)) {
            $this->deny('request', 'Die Anfrage gibt es nicht.');
        }
        if (! $locked->isOpen() || ($status !== null && $locked->status !== $status)) {
            $this->deny('request', 'Die Anfrage ist bereits erledigt oder verfallen.');
        }

        return $locked;
    }

    /** Abschluss: Angaben und Hashes löschen, Status setzen (RG6). */
    private function close(AccountRequest $request, string $status, ?Authenticatable $actor): void
    {
        self::clear($request, $status);
        if ($actor !== null && $request->decided_by_id === null && $request->requested_by_id !== $this->id($actor)) {
            $request->forceFill(['decided_by_id' => $this->id($actor), 'decided_at' => now()]);
        }
        $request->save();
    }

    private static function clear(AccountRequest $request, string $status): void
    {
        $request->forceFill(['status' => $status, 'email' => null, 'email_hash' => null, 'display_name' => null, 'token_hash' => null]);
    }

    private function newToken(AccountRequest $request): string
    {
        $token = Str::random(64);
        $request->forceFill(['token_hash' => $this->tokenHash($token)]);

        return $token;
    }

    private function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    private function emailHash(string $email): string
    {
        return PseudonymousKey::of('eduksx-account-requests', $email);
    }

    private function normalizeEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->deny('email', 'Bitte eine gültige E-Mail-Adresse angeben.');
        }

        return $email;
    }

    private function normalizeName(?string $name): ?string
    {
        if (! config('eduksx.account_requests.display_name', false)) {
            return null;
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\p{C}<>]/u', $name) === 1) {
            $this->deny('display_name', 'Bitte einen Namen angeben (höchstens 100 Zeichen).');
        }

        return $name;
    }

    private function assertRole(string $role, ?string $organizationId, string $field): void
    {
        if (! in_array($role, $this->accounts->assignableRoles($organizationId), true)) {
            $this->deny($field, 'Diese Rolle kann hier nicht vergeben werden.');
        }
    }

    private function assertActor(Authenticatable $actor, string ...$rights): void
    {
        $allowed = false;
        foreach ($rights as $right) {
            $allowed = $allowed || $this->allows($actor, $right);
        }
        if (! $allowed || ! $this->accounts->isActive($actor)) {
            $this->deny('request', self::NO_RIGHT);
        }
    }

    private function allows(Authenticatable $actor, string $right): bool
    {
        return Gate::forUser($actor)->allows($right);
    }

    /** Begrenzung, die abweist (Einladung). */
    private function limit(string $kind, string $key, string $setting, string $field): void
    {
        if (! $this->hit($kind, $key, $setting)) {
            $this->deny($field, 'Zu viele Einladungen. Bitte später erneut versuchen.');
        }
    }

    /** Zähler erhöhen; false, wenn die Grenze erreicht ist. Schlüssel pseudonym (PseudonymousKey). */
    private function hit(string $kind, string $key, string $setting): bool
    {
        [$max, $seconds] = (array) config('eduksx.account_requests.limits.'.$setting, [10, 3600]) + [10, 3600];
        $name = 'eduksx-'.$kind.':'.PseudonymousKey::of('eduksx-'.$kind, $key);
        if (RateLimiter::tooManyAttempts($name, (int) $max)) {
            return false;
        }
        RateLimiter::hit($name, (int) $seconds);

        return true;
    }

    private function send(string $email, string $kind, #[\SensitiveParameter] ?string $token = null, ?int $hours = null): void
    {
        $url = null;
        if ($token !== null) {
            $path = $kind === 'confirm' ? 'confirm' : 'activate';
            // nie url(): Der Host der Anfrage gehört nicht in eine Mail (#520)
            $url = rtrim((string) config('app.url'), '/').'/'.trim((string) config('eduksx.account_requests.links.'.$path), '/').'/'.$token;
        }
        // Fehler beim Einreihen bleiben im Mail-Protokoll sichtbar; die Antwort an die Person ändert sich nicht (RG7)
        rescue(fn () => Mail::to($email)->queue(new AccountRequestMail($kind, $url, $hours)), report: true);
    }

    private function invitationDays(): int
    {
        return $this->setting('auth.invitation_days', 7, 14);
    }

    private function activationHours(): int
    {
        return $this->setting('auth.activation_hours', 72, 72);
    }

    private function setting(string $key, int $default, int $max): int
    {
        $settings = app(Settings::class);
        $value = array_key_exists($key, $settings->definitions()) ? $settings->int($key) : $default;

        return max(1, min($max, $value));
    }

    private function id(Authenticatable $account): string
    {
        return (string) $account->getAuthIdentifier();
    }

    /** @param  array<string, mixed>  $details  nur Art, Rolle, Zahlen (R12): nie Adresse, Hash, Token, Name */
    private function log(string $action, AccountRequest $request, ?Authenticatable $actor, array $details, string $result = 'ok', ?string $accountId = null): void
    {
        self::record($action, $request, $actor, $details, $result, $accountId);
    }

    /** @param  array<string, mixed>  $details */
    private static function record(string $action, AccountRequest $request, ?Authenticatable $actor, array $details, string $result = 'ok', ?string $accountId = null): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        $id = $actor !== null ? (string) $actor->getAuthIdentifier() : null;
        $details += $accountId !== null ? ['account_id' => $accountId] : [];
        SecurityLog::step($action, ['type' => 'account_request', 'id' => $request->id], $result, $request->organization_id, $details, null,
            $actor !== null ? new Actor('user', Str::isUuid((string) $id) ? $id : null) : Actor::system());
    }

    private function deny(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
