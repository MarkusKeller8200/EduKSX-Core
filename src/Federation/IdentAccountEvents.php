<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Konten aus Ident (S3, Core #184): S4-Ereignisse zu Konten und Organisationen an das Modul weitergeben
 * ({@see AccountLifecycle}). Eingeschaltet mit `eduksx.federation.ident_provider` (Schlüssel des Anbieters, über den
 * Ident anmeldet); dessen Aussteller ergibt mit dem `subject` des Ereignisses die Verknüpfung in `identity_links`.
 *
 * - Unbekanntes Subjekt (nie angemeldet, schon gelöscht): keine Wirkung; Protokoll nur Art, nie das Subjekt (D4).
 * - Modul ohne `AccountLifecycle` oder Fehler im Modul: 500, Ident wiederholt. Im Protokoll nur Art und Fehlerklasse,
 *   kein Subjekt, keine Konto-ID, kein Ausnahmetext (Q3).
 * - Sicherheitsprotokoll mit fester Feldliste: Ziel Konto bzw. Organisation (ID), Ergebnis, Anbieter (Q4). Nach einer
 *   Löschung entfernt `SecurityLog::forget()` die Konto-ID aus allen Einträgen; es bleibt das Pseudonym (D3).
 *
 * @experimental
 */
final class IdentAccountEvents
{
    public const USER_DISABLED = 'ident.user.disabled';

    public const USER_DELETED = 'ident.user.deleted';

    public const ORGANIZATION_DELETED = 'ident.organization.deleted';

    /** Ist ein Anbieter für Ident genannt? */
    public static function enabled(): bool
    {
        return self::providerKey() !== null;
    }

    public static function providerKey(): ?string
    {
        $key = config('eduksx.federation.ident_provider');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /** Listener anhängen (CoreServiceProvider, nur wenn eingeschaltet). */
    public static function listen(): void
    {
        Event::listen('eduksx:'.self::USER_DISABLED, fn (PlatformEventReceived $e) => self::userDisabled($e));
        Event::listen('eduksx:'.self::USER_DELETED, fn (PlatformEventReceived $e) => self::userDeleted($e));
        Event::listen('eduksx:'.self::ORGANIZATION_DELETED, fn (PlatformEventReceived $e) => self::organizationDeleted($e));
    }

    public static function userDisabled(PlatformEventReceived $event): void
    {
        [$provider, $accountId] = self::account($event);
        if ($accountId === null) {
            return;
        }
        self::run($event, fn (AccountLifecycle $accounts) => $accounts->lock($accountId));
        FederationAudit::lifecycle('account.locked_by_ident', $provider, 'account', $accountId);
    }

    public static function userDeleted(PlatformEventReceived $event): void
    {
        [$provider, $accountId] = self::account($event);
        if ($accountId === null) {
            return;
        }
        self::run($event, fn (AccountLifecycle $accounts) => $accounts->delete($accountId));
        IdentityLinks::forgetAccount($accountId);
        FederationAudit::lifecycle('account.deleted_by_ident', $provider, 'account', $accountId);
        // Bezug auf das Konto im Sicherheitsprotokoll entfernen (F79): der Nachweis bleibt mit dem Pseudonym `target_ref` (D3)
        if (SecurityLog::installed()) {
            SecurityLog::forget($accountId);
        }
    }

    public static function organizationDeleted(PlatformEventReceived $event): void
    {
        $organizationId = $event->data['organization_id'] ?? null;
        $provider = self::providerKey();
        if (! is_string($organizationId) || $provider === null) {
            return;
        }
        self::run($event, fn (AccountLifecycle $accounts) => $accounts->removeOrganization($organizationId));
        FederationAudit::lifecycle('organization.removed_by_ident', $provider, 'organization', $organizationId, $organizationId);
    }

    /**
     * Anbieter und Konto-ID zum `subject` des Ereignisses; Konto-ID null, wenn keine Verknüpfung besteht.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function account(PlatformEventReceived $event): array
    {
        $key = self::providerKey();
        $subject = $event->data['subject'] ?? null;
        $provider = $key !== null ? Federation::provider($key) : null;
        if ($provider === null) {
            Log::error('eduksx.federation.ident_provider_missing', ['type' => $event->type]);

            throw ProblemException::common(500, 'event_failed', 'Anbieter für Ident ist nicht eingerichtet.');
        }
        $accountId = is_string($subject) && $subject !== '' ? IdentityLinks::accountForSubject($provider->issuer, $subject) : null;
        if ($accountId === null) {
            Log::info('eduksx.federation.event_unmatched', ['type' => $event->type]);
        }

        return [$provider->key, $accountId];
    }

    /** @param  callable(AccountLifecycle): void  $step */
    private static function run(PlatformEventReceived $event, callable $step): void
    {
        $accounts = Federation::accounts();
        if (! $accounts instanceof AccountLifecycle) {
            Log::error('eduksx.federation.lifecycle_missing', ['type' => $event->type]);

            throw ProblemException::common(500, 'event_failed', 'Das Modul nimmt Konto-Ereignisse nicht entgegen.');
        }
        try {
            $step($accounts);
        } catch (Throwable $e) {
            Log::error('eduksx.federation.lifecycle_failed', ['type' => $event->type, 'error' => class_basename($e)]);

            throw ProblemException::common(500, 'event_failed', 'Das Modul hat das Ereignis nicht verarbeitet.');
        }
    }
}
