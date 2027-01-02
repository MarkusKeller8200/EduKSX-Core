<?php

namespace EduKSX\Core\Events;

use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ProfileClaims;
use EduKSX\Core\Federation\ProfileRefresh;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Konten aus Ident (S3, Core #184 und #302): S4-Ereignisse zu Konten, Zugehörigkeiten und Organisationen an das Modul weitergeben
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
    /** Name, Adresse oder etwas anderes geändert; nennt weder Werte noch was (KONZEPT-PLATTFORM S4). */
    public const USER_UPDATED = 'ident.user.updated';

    public const USER_DISABLED = 'ident.user.disabled';

    public const USER_DELETED = 'ident.user.deleted';

    public const MEMBERSHIP_REMOVED = 'ident.membership.removed';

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

    /**
     * Einrichtung prüfen (für `eduksx:anmeldung-pruefen`): null, wenn alles bereit ist, sonst ein Hinweis ohne
     * Personendaten. Ist etwas falsch, endet jedes Konto-Ereignis mit 500 und hält damit auch die übrigen
     * Bereinigungen desselben Ereignisses (Sperrstand, Zugang ohne Konto) auf, bis Ident aufgibt.
     */
    public static function misconfiguration(): ?string
    {
        $key = self::providerKey();
        if ($key === null) {
            return null;
        }
        try {
            if (Federation::provider($key) === null) {
                return "eduksx.federation.ident_provider nennt «{$key}», der Anbieter ist nicht eingerichtet.";
            }
        } catch (\InvalidArgumentException $e) {
            return 'Anbieter für Ident ungültig: '.$e->getMessage();
        }
        if (! Federation::accounts() instanceof AccountLifecycle) {
            return 'Das Kontomodell des Moduls setzt Federation\\AccountLifecycle nicht um (Federation::accountsUsing()).';
        }
        $profile = ProfileClaims::misconfiguration(Federation::provider($key));
        if ($profile !== null) {
            return $profile;
        }
        if (! Schema::hasTable(Federation::TABLE)) {
            return 'Tabelle '.Federation::TABLE.' fehlt: vendor:publish --tag='.Federation::MIGRATIONS_TAG.' und migrieren.';
        }

        return null;
    }

    /** Listener anhängen (CoreServiceProvider, nur wenn eingeschaltet). */
    public static function listen(): void
    {
        Event::listen('eduksx:'.self::USER_UPDATED, fn (PlatformEventReceived $e) => self::userUpdated($e));
        Event::listen('eduksx:'.self::USER_DISABLED, fn (PlatformEventReceived $e) => self::userDisabled($e));
        Event::listen('eduksx:'.self::USER_DELETED, fn (PlatformEventReceived $e) => self::userDeleted($e));
        Event::listen('eduksx:'.self::MEMBERSHIP_REMOVED, fn (PlatformEventReceived $e) => self::membershipRemoved($e));
        Event::listen('eduksx:'.self::ORGANIZATION_DELETED, fn (PlatformEventReceived $e) => self::organizationDeleted($e));
    }

    /** Merkmal «Angaben prüfen» setzen (FA9, #686); ohne {@see ProfileRefresh::enabled()} keine Wirkung. Entsperrt nie. */
    public static function userUpdated(PlatformEventReceived $event): void
    {
        if (! ProfileRefresh::enabled()) {
            return;
        }
        [, $accountId] = self::account($event);
        if ($accountId !== null) {
            ProfileRefresh::mark($accountId);
        }
    }

    public static function userDisabled(PlatformEventReceived $event): void
    {
        [$provider, $accountId] = self::account($event);
        if ($accountId === null) {
            return;
        }
        self::run($event, fn (AccountLifecycle $accounts) => $accounts->lock($accountId));
        self::forgetClaims($event);
        FederationAudit::lifecycle('account.locked_by_ident', $provider, 'account', $accountId);
    }

    /**
     * Gehört das Konto zu dieser Kennung aus Ident einer auf die lokale Anmeldung zurückgekehrten Organisation (AU4, #632)? Dann löscht
     * eine Meldung von Ident es nicht, und es kommt auch nicht ins Löschregister.
     *
     * @internal
     */
    public static function keeps(string $subject): bool
    {
        $issuer = IdentAccounts::issuer();
        $accountId = $issuer !== null && Schema::hasTable(Federation::TABLE) ? IdentityLinks::accountForSubject($issuer, $subject) : null;

        return $accountId !== null && AuthMode::returnStanding($accountId) !== null;
    }

    public static function userDeleted(PlatformEventReceived $event): void
    {
        $subject = $event->data['subject'] ?? null;
        if (is_string($subject) && $subject !== '') {
            // auch ohne lokale Verknüpfung: Anträge und Einträge mit der Kennung aus Ident (HI8, P2)
            self::forgetSubject($subject);
        }
        [$provider, $accountId] = self::account($event);
        if ($accountId === null) {
            return;
        }
        if (AuthMode::returnStanding($accountId) !== null) {
            FederationAudit::lifecycle('account.deletion_ignored', $provider, 'account', $accountId);   // Organisation wieder lokal: Die Schule entscheidet (AU4)

            return;
        }
        $dropped = false;
        self::run($event, function (AccountLifecycle $accounts) use ($event, $subject, $provider, &$dropped): void {
            $dropped = is_string($subject) && LinkManagement::dropDeleted(self::provider($event)->issuer, $subject, $provider, $accounts);
        });
        if ($dropped) {
            return;   // mehrere Verknüpfungen: Wem das Konto gehört, ist offen (KONZEPT-ANMELDUNG §4a, VK10)
        }
        self::run($event, fn (AccountLifecycle $accounts) => $accounts->delete($accountId));
        self::forgetClaims($event);
        self::deleted($provider, $accountId);
    }

    /**
     * Nach `AccountLifecycle::delete()`: Verknüpfungen und Vermerke des Bestandsabgleichs entfernen, Ausführung
     * festhalten, Bezug im Sicherheitsprotokoll entfernen. Ein Weg für Ereignis und Bestandsabgleich (#310, §4.2).
     *
     * @param  array<string, string>  $details  z. B. `origin: reconciliation`
     */
    public static function deleted(string $provider, string $accountId, array $details = []): void
    {
        // vor dem Entfernen der Verknüpfung: die Kennungen aus Ident dieses Kontos vergessen (HI8; auch Bestandsabgleich)
        $issuer = self::issuerOf($provider);
        if ($issuer !== null && Schema::hasTable(Federation::TABLE)) {
            foreach (DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->pluck('subject')->all() as $subject) {
                if (is_string($subject) && $subject !== '') {
                    self::forgetSubject($subject);
                }
            }
        }
        IdentityLinks::forgetAccount($accountId);
        IdentReconciliation::forgetAccount($accountId);
        FederationAudit::lifecycle('account.deleted_by_ident', $provider, 'account', $accountId, null, $details);
        // Bezug auf das Konto im Sicherheitsprotokoll entfernen (F79): der Nachweis bleibt mit dem Pseudonym `target_ref` (D3)
        if (SecurityLog::installed()) {
            SecurityLog::forget($accountId);
        }
    }

    /**
     * Zugehörigkeit entzogen (#302). Ohne `subject` (Konto in Ident noch ohne Anmeldung) kennt kein Modul die Person:
     * keine Wirkung, wie bei einem unbekannten Subjekt.
     */
    public static function membershipRemoved(PlatformEventReceived $event): void
    {
        $organizationId = $event->data['organization_id'] ?? null;
        if (! is_string($organizationId)) {
            Log::info('eduksx.federation.event_unmatched', ['type' => $event->type]);

            return;
        }
        [$provider, $accountId] = self::account($event);
        if ($accountId === null) {
            return;
        }
        if (IdentTransitions::returned($organizationId)) {
            FederationAudit::lifecycle('membership.removal_ignored', $provider, 'account', $accountId, $organizationId);

            return;
        }
        self::run($event, fn (AccountLifecycle $accounts) => $accounts->removeMembership($accountId, $organizationId));
        self::membershipGone($provider, $accountId, $organizationId);
    }

    /**
     * Nach `AccountLifecycle::removeMembership()`: Vermerke dieser Zugehörigkeit entfernen und die Ausführung festhalten.
     * Ein Weg für Ereignis und Bestandsabgleich (#310).
     *
     * @param  array<string, string>  $details  z. B. `origin: reconciliation`
     */
    public static function membershipGone(string $provider, string $accountId, string $organizationId, array $details = []): void
    {
        IdentReconciliation::forgetMembership($accountId, $organizationId);
        DormantAssignments::leave($accountId, $organizationId);
        FederationAudit::lifecycle('membership.removed_by_ident', $provider, 'account', $accountId, $organizationId, $details);
    }

    public static function organizationDeleted(PlatformEventReceived $event): void
    {
        $organizationId = $event->data['organization_id'] ?? null;
        $provider = self::provider($event)->key;
        if (! is_string($organizationId)) {
            return;
        }
        if (IdentTransitions::returned($organizationId)) {
            FederationAudit::lifecycle('organization.removal_ignored', $provider, 'organization', $organizationId, $organizationId);

            return;
        }
        self::run($event, fn (AccountLifecycle $accounts) => $accounts->removeOrganization($organizationId));
        IdentClaims::forgetOrganization($organizationId);   // Claims dieser Organisation löschen (#221, P221-5)
        FederationAudit::lifecycle('organization.removed_by_ident', $provider, 'organization', $organizationId, $organizationId);
    }

    /**
     * Ein Konto ist in Ident gelöscht (HI8, Core #320): offene Anträge auf einen Halt und auf Aufhebung einer
     * Einschränkung, die es gestellt hat oder deren Auswahl es nennt, fallen weg; in entschiedenen wird die Kennung
     * entfernt, im Sicherheitsprotokoll der Bezug (F79). Wie das Vergessen im lokalen Betrieb, mit der Kennung aus Ident
     * zeichengenau.
     */
    public static function forgetSubject(string $subject): void
    {
        AuditHolds::forget($subject, true);
        ProcessingRestrictions::forget($subject, true);
        AccountReferences::forget($subject, true);   // E104: nur eine nicht rückführbare Ersatzreferenz bleibt
        AccessAudit::dropCounters($subject, true);   // offene Zähler würden die Kennung später neu ins Protokoll schreiben
        if (SecurityLog::installed()) {
            SecurityLog::forgetIdentSubject($subject);
        }
    }

    private static function issuerOf(string $provider): ?string
    {
        try {
            return Federation::provider($provider)?->issuer;   // gelesen wie beim Ereignis
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** Claims von Ident zum `subject` des Ereignisses löschen (#221, P221-5). */
    private static function forgetClaims(PlatformEventReceived $event): void
    {
        $subject = $event->data['subject'] ?? null;
        if (is_string($subject) && $subject !== '') {
            IdentClaims::forgetSubject(self::provider($event)->issuer, $subject);
        }
    }

    /**
     * Anbieter und Konto-ID zum `subject` des Ereignisses; Konto-ID null, wenn keine Verknüpfung besteht.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function account(PlatformEventReceived $event): array
    {
        $provider = self::provider($event);
        $subject = $event->data['subject'] ?? null;
        $accountId = is_string($subject) && $subject !== '' ? IdentityLinks::accountForSubject($provider->issuer, $subject) : null;
        if ($accountId === null) {
            Log::info('eduksx.federation.event_unmatched', ['type' => $event->type]);
        }

        return [$provider->key, $accountId];
    }

    /** Anbieter aus `eduksx.federation.ident_provider`; fehlt oder ungültig → 500 (Ident wiederholt). */
    private static function provider(PlatformEventReceived $event): Provider
    {
        $key = self::providerKey();
        try {
            $provider = $key !== null ? Federation::provider($key) : null;
        } catch (\InvalidArgumentException) {
            $provider = null;
        }
        if ($provider === null) {
            Log::error('eduksx.federation.ident_provider_missing', ['type' => $event->type]);

            throw ProblemException::common(500, 'event_failed', 'Anbieter für Ident ist nicht eingerichtet.');
        }

        return $provider;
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
