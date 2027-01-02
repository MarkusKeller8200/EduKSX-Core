<?php

namespace EduKSX\Core\Access;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Vier-Augen-Vergabe sensibler Rollen als **optionaler Baustein** (#49, Entscheid 06.12.2026; Quelle Registry
 * `App\Access\RoleRequests`, KONZEPT-ADMIN AD6/AD7, U32). Module schalten sie ein, indem sie die Rollen nennen
 * (`eduksx.role_requests.roles`) und RoleRequestAccounts binden; Glossary kann ohne Antrag bleiben.
 *
 * 1. Antrag mit Auftragsreferenz durch eine Person mit `request_ability` (nicht für sich selbst); höchstens ein offener
 *    Antrag je Zielperson (auch per Datenbank-Index).
 * 2. Bestätigen oder ablehnen durch eine **andere** Person mit `confirm_ability`, die weder Antragsteller:in noch
 *    Zielperson ist; bestätigen darf nicht, wer die eigene Rolle erst seit `approver_role_days` hat oder von der
 *    antragstellenden Person angelegt wurde. Zurückziehen darf auch die antragstellende Person.
 * 3. Beim Bestätigen in einer Transaktion neu gelesen und gesperrt: Antrag offen, Zielperson aktiv mit unveränderter
 *    Rolle, antragstellende Person aktiv und weiterhin mit `request_ability`.
 * 4. Verfall nach `valid_days` (30, höchstens 30; #678) bzw. sobald die antragstellende Person gesperrt wird oder das Recht verliert
 *    (`expireRequestedBy`); entschiedene Anträge werden nach `retention_days` (30, höchstens 30; #679) gelöscht, verfallene nach
 *    `expired_retention_days` (30), nie später als die entschiedenen (`prune`).
 * 5. Der Grund kommt aus der festen Auswahl {@see RoleRequest::REASONS} (#679, Adminseiten E2-2). Er steht weder im Sicherheitsprotokoll
 *    noch in der Historie und ist mit dem Entscheid oder Verfall gelöscht.
 *
 * Jeder Schritt steht im Sicherheitsprotokoll (nur IDs, Rolle, Auftragsreferenz) und löst RoleRequestChanged aus.
 * Fehler kommen als ValidationException mit deutscher Meldung (Feld `role`, `mandate_reference` oder `request`).
 * Geschützte Konten und «letztes Admin-Konto bleibt» prüft die Kontoverwaltung des Moduls.
 *
 * @experimental
 */
final class RoleRequests
{
    /** @var (Closure(Authenticatable, ?Authenticatable): ?string)|null zusätzliche Sperre (z. B. Testmodus) */
    private static ?Closure $deny = null;

    public function __construct(private readonly RoleRequestAccounts $accounts) {}

    /** Zusätzliche Regel des Moduls: Grund zurückgeben, um den Schritt zu verbieten (z. B. Testpersonen). */
    public static function denyUsing(?Closure $callback): void
    {
        self::$deny = $callback;
    }

    /** @return list<string> Rollen, die nur über einen Antrag vergeben werden; leer = Baustein aus */
    public static function roles(): array
    {
        return array_values(array_map('strval', (array) config('eduksx.role_requests.roles', [])));
    }

    /** Braucht diese Rolle einen Antrag (statt direkter Vergabe)? */
    public static function requiresRequest(string $role): bool
    {
        return in_array($role, self::roles(), true);
    }

    public static function validDays(): int
    {
        return min(Assignments::REQUEST_DAYS, max(1, (int) config('eduksx.role_requests.valid_days', Assignments::REQUEST_DAYS)));
    }

    public function request(Authenticatable $actor, Authenticatable $target, string $role, string $reference, ?string $reason = null): RoleRequest
    {
        if ($reason !== null && (! in_array($reason, RoleRequest::REASONS, true) || ! RoleRequest::keepsReason())) {
            $this->deny('reason', (string) __('eduksx::admin.reason_missing'));
        }
        if (! self::requiresRequest($role)) {
            $this->deny('role', 'Für diese Rolle ist kein Antrag vorgesehen.');
        }
        if (! $this->allows($actor, 'request_ability') || ! $this->accounts->isActive($actor)) {
            $this->deny('role', 'Für diesen Schritt fehlt das Recht.');
        }
        if ($this->id($actor) === $this->id($target)) {
            $this->deny('role', 'Für das eigene Konto kann kein Antrag gestellt werden.');
        }
        $this->denyByModule($actor, $target);
        if ($this->accounts->role($target) === $role) {
            $this->deny('role', 'Das Konto hat diese Rolle bereits.');
        }
        if (! $this->accounts->isActive($target)) {
            $this->deny('role', 'Das Konto ist gesperrt.');
        }
        $reference = trim($reference);
        if (preg_match(RoleRequest::REFERENCE_PATTERN, $reference) !== 1) {
            $this->deny('mandate_reference', 'Bitte nur die Geschäfts- oder Beschlussnummer angeben (Buchstaben, Ziffern, Punkt, Schrägstrich, Bindestrich; höchstens 50 Zeichen).');
        }
        $this->expireOpenFor($this->id($target), onlyOverdue: true);
        if (RoleRequest::query()->where('target_user_id', $this->id($target))->where('status', 'pending')->exists()) {
            $this->deny('role', 'Für dieses Konto ist bereits ein Antrag offen.');
        }

        $request = new RoleRequest;
        $request->forceFill([
            'organization_id' => $this->accounts->organizationId($target),
            'target_user_id' => $this->id($target),
            'requested_role' => $role,
            'previous_role' => $this->accounts->role($target),
            'mandate_reference' => $reference,
            'requested_by_id' => $this->id($actor),
            'expires_at' => now()->addDays(self::validDays()),
        ]);
        try {
            // eigene (Teil-)Transaktion: ein Fehler am Index bricht unter PostgreSQL keine äussere Transaktion ab
            DB::transaction(function () use ($request, $reason): void {
                $request->save();
                $request->keepReason($reason);
            });
        } catch (UniqueConstraintViolationException) {
            $this->deny('role', 'Für dieses Konto ist bereits ein Antrag offen.');
        }
        $this->log('roles.requested', $request, $actor, ['user_id' => $request->target_user_id, 'role_request_id' => $request->id, 'role' => $role]);
        RoleRequestChanged::dispatch($request, 'requested');

        return $request;
    }

    public function approve(Authenticatable $actor, RoleRequest $request): void
    {
        $this->denyByModule($actor, $this->accounts->find($request->target_user_id));
        $this->assertDecider($actor, $request, allowRequester: false);
        try {
            $request = DB::transaction(function () use ($actor, $request): RoleRequest {
                $locked = $this->lockOpen($request);
                $this->assertDecider($actor, $locked, allowRequester: false);
                $reason = $this->approverBlockReason($actor, $locked);
                if ($reason !== null) {
                    $this->deny('request', $reason);
                }
                $target = $this->accounts->find($locked->target_user_id, lock: true);
                if ($target === null || ! $this->accounts->isActive($target)) {
                    $this->deny('request', 'Das Konto ist gesperrt; der Antrag lässt sich nicht bestätigen.');
                }
                if ($this->accounts->role($target) !== $locked->previous_role) {
                    $this->deny('request', 'Die Rolle des Kontos hat sich seit dem Antrag geändert. Bitte den Antrag neu stellen.');
                }
                $requester = $locked->requested_by_id !== null ? $this->accounts->find($locked->requested_by_id) : null;
                if ($requester === null || ! $this->accounts->isActive($requester) || ! $this->allows($requester, 'request_ability')) {
                    $this->deny('request', 'Die antragstellende Person ist nicht mehr berechtigt; der Antrag lässt sich nicht bestätigen.');
                }

                $previous = $this->accounts->role($target);
                $this->accounts->assignRole($target, $locked->requested_role);
                $locked->keepReason(null);
                $locked->forceFill(['status' => 'approved', 'decided_by_id' => $this->id($actor), 'decided_at' => now()])->save();
                $this->log('roles.approved', $locked, $actor, [
                    'user_id' => $locked->target_user_id, 'role_request_id' => $locked->id, 'requested_by_id' => $locked->requested_by_id,
                ]);
                $this->log('roles.changed', $locked, $actor, [
                    'user_id' => $locked->target_user_id, 'from' => $previous, 'to' => $locked->requested_role, 'role_request_id' => $locked->id,
                ]);

                return $locked;
            });
        } catch (StaleModel) {
            $this->deny('request', 'Über den Antrag wurde inzwischen entschieden. Bitte die Seite neu laden.');
        }
        RoleRequestChanged::dispatch($request, 'approved');
    }

    /** Ablehnen (andere berechtigte Person) bzw. zurückziehen (antragstellende Person). */
    public function reject(Authenticatable $actor, RoleRequest $request): void
    {
        $this->denyByModule($actor, $this->accounts->find($request->target_user_id));
        $this->assertDecider($actor, $request, allowRequester: true);
        $withdrawn = false;
        try {
            $request = DB::transaction(function () use ($actor, $request, &$withdrawn): RoleRequest {
                $locked = $this->lockOpen($request);
                $this->assertDecider($actor, $locked, allowRequester: true);
                $withdrawn = $locked->requested_by_id !== null && $this->id($actor) === $locked->requested_by_id;
                $locked->keepReason(null);
                $locked->forceFill([
                    'status' => 'rejected',
                    'decided_by_id' => $withdrawn ? null : $this->id($actor),
                    'decided_at' => now(),
                ])->save();
                $this->log('roles.rejected', $locked, $actor, [
                    'user_id' => $locked->target_user_id, 'role_request_id' => $locked->id, 'withdrawn' => $withdrawn,
                ]);

                return $locked;
            });
        } catch (StaleModel) {
            $this->deny('request', 'Über den Antrag wurde inzwischen entschieden. Bitte die Seite neu laden.');
        }
        RoleRequestChanged::dispatch($request, $withdrawn ? 'withdrawn' : 'rejected');
    }

    /** Offene Anträge für eine Person verfallen lassen (alle bzw. nur die überfälligen), z. B. nach Rollenwechsel. */
    public function expireOpenFor(string $targetId, bool $onlyOverdue = false): int
    {
        $query = RoleRequest::query()->where('target_user_id', $targetId)->where('status', 'pending');
        if ($onlyOverdue) {
            $query->where('expires_at', '<=', now());
        }

        return $this->expire($query->get()->all(), 'target');
    }

    /** Offene Anträge, die eine Person gestellt hat, verfallen lassen (gesperrt bzw. ohne Recht). */
    public function expireRequestedBy(string $requesterId): int
    {
        return $this->expire(RoleRequest::query()->where('requested_by_id', $requesterId)->where('status', 'pending')->get()->all(), 'requester');
    }

    /** Alle überfälligen Anträge verfallen lassen (Zeitplan). */
    public function expireOverdue(): int
    {
        return $this->expire(RoleRequest::query()->where('status', 'pending')->where('expires_at', '<=', now())->get()->all(), 'overdue');
    }

    /** Entschiedene und verfallene Anträge nach höchstens 30 Tagen löschen (#678, #679); der Nachweis bleibt im Sicherheitsprotokoll. */
    public static function prune(?int $days = null): int
    {
        $days = min(Assignments::REQUEST_DAYS, max(1, $days ?? (int) config('eduksx.role_requests.retention_days', Assignments::REQUEST_DAYS)));

        $expired = min($days, max(1, (int) config('eduksx.role_requests.expired_retention_days', Assignments::REQUEST_DAYS)));

        return (int) RoleRequest::query()->whereIn('status', ['approved', 'rejected', 'expired'])->where('decided_at', '<', now()->subDays($days))->delete()
            + (int) RoleRequest::query()->where('status', 'expired')->where('decided_at', '<', now()->subDays($expired))->delete();
    }

    /**
     * Darf diese Person bestätigen? Nicht, wer die eigene Rolle erst seit kurzem hat oder von der antragstellenden
     * Person angelegt wurde (gegen Strohmann-Konten). null = ja.
     */
    public function approverBlockReason(Authenticatable $actor, RoleRequest $request): ?string
    {
        $days = max(0, (int) config('eduksx.role_requests.approver_role_days', 7));
        $since = $this->accounts->roleChangedAt($actor);
        if ($since !== null && $since > now()->subDays($days)) {
            return 'Wer die eigene Rolle in den letzten '.$days.' Tagen erhalten hat, bestätigt keine Anträge.';
        }
        if ($request->requested_by_id !== null && $this->accounts->createdBy($actor) === $request->requested_by_id) {
            return 'Wer von der antragstellenden Person angelegt wurde, bestätigt deren Anträge nicht.';
        }

        return null;
    }

    /** @param  array<int, RoleRequest>  $requests */
    private function expire(array $requests, string $reason): int
    {
        foreach ($requests as $request) {
            DB::transaction(function () use ($request): void {
                $request->keepReason(null);
                $request->forceFill(['status' => 'expired', 'decided_at' => now()])->save();
            });
            $this->log('roles.request_expired', $request, null, [
                'user_id' => $request->target_user_id, 'role_request_id' => $request->id, 'reason' => $reason,
            ]);
            RoleRequestChanged::dispatch($request, 'expired');
        }

        return count($requests);
    }

    private function lockOpen(RoleRequest $request): RoleRequest
    {
        $locked = RoleRequest::query()->lockForUpdate()->find($request->id);
        if (! $locked instanceof RoleRequest || $locked->status !== 'pending') {
            $this->deny('request', 'Der Antrag ist bereits erledigt.');
        }
        if (! $locked->isOpen()) {
            $this->deny('request', 'Der Antrag ist verfallen. Bitte bei Bedarf neu stellen.');
        }

        return $locked;
    }

    private function assertDecider(Authenticatable $actor, RoleRequest $request, bool $allowRequester): void
    {
        if ($request->status === 'pending' && ! $request->isOpen()) {
            $this->expireOpenFor($request->target_user_id, onlyOverdue: true);
            $this->deny('request', 'Der Antrag ist verfallen. Bitte bei Bedarf neu stellen.');
        }
        if ($request->status !== 'pending') {
            $this->deny('request', 'Der Antrag ist bereits erledigt.');
        }
        if ($this->id($actor) === $request->target_user_id) {
            $this->deny('request', 'Über einen Antrag für das eigene Konto entscheidet eine andere Person.');
        }
        $isRequester = $request->requested_by_id !== null && $this->id($actor) === $request->requested_by_id;
        if ($isRequester && ! $allowRequester) {
            $this->deny('request', 'Die Bestätigung muss eine zweite Person geben, nicht die antragstellende.');
        }
        $allowed = $this->allows($actor, 'confirm_ability') || ($isRequester && $this->allows($actor, 'request_ability'));
        if (! $this->accounts->isActive($actor) || ! $allowed) {
            $this->deny('request', 'Für diesen Schritt fehlt das Recht.');
        }
    }

    private function denyByModule(Authenticatable $actor, ?Authenticatable $target): void
    {
        $reason = self::$deny !== null ? (self::$deny)($actor, $target) : null;
        if (is_string($reason) && $reason !== '') {
            $this->deny('role', $reason);
        }
    }

    private function allows(Authenticatable $user, string $key): bool
    {
        $ability = config('eduksx.role_requests.'.$key);

        return is_string($ability) && $ability !== '' && Gate::forUser($user)->allows($ability);
    }

    private function id(Authenticatable $account): string
    {
        return (string) $account->getAuthIdentifier();
    }

    /** @param  array<string, mixed>  $details */
    private function log(string $action, RoleRequest $request, ?Authenticatable $actor, array $details): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        $id = $actor !== null ? $this->id($actor) : null;
        SecurityLog::record($action, $request->organization_id, $details, $request->mandate_reference,
            $actor !== null ? new Actor('user', Str::isUuid((string) $id) ? $id : null) : Actor::system());
    }

    private function deny(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
