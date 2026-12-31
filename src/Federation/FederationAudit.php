<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Anmeldung über OIDC im Sicherheitsprotokoll (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regel 10, Auflagen P4 und P7;
 * #220). Feste Feldliste: Ereignis, Zeitpunkt (vom Protokoll), Anbieter, interne Konto-ID (als handelnde Person),
 * Fehlercode. Nie das Subjekt, eine E-Mail-Adresse, ein Token, `sid`, `amr` oder Rohmeldungen des Anbieters. Schreibt
 * nur, wenn die Tabelle des Sicherheitsprotokolls angelegt ist. Aufbewahrung: Frist des Sicherheitsprotokolls (1 Jahr,
 * DB-E15); eine eigene Frist für das Anmeldeprotokoll (AN6) entscheidet die projektverantwortliche Person. Die Konto-ID
 * steht nur als handelnde Person im Protokoll, wenn sie eine UUID ist (Spalte `actor_id`, DB-Standard); sonst ohne Person.
 *
 * #353 (Auflage R12): `logout.succeeded` beim Abmelden; `step_up.succeeded`/`step_up.failed` bei der Bestätigung über den Anbieter;
 * bei `login.succeeded` und `step_up.succeeded` die Zusatzangabe `factor: provider`, wenn der Anbieter den zweiten
 * Faktor belegt hat. Nie `acr`/`amr` selbst, nie `hd`. Alle drei fallen in die Grundfrist des Sicherheitsprotokolls
 * (Kategorie `security`, 1 Jahr; kein eigenes Präfix in SecurityRetention).
 *
 * #415: `logout.by_provider`, wenn der Anbieter die Abmeldung einer Person mit Konto meldet; `logout.rejected` mit festem
 * Code bei einer abgewiesenen Meldung. Nie `sid`, `sub` oder `jti`.
 *
 * #428: Beim Anbieter für Ident trägt ein Eintrag die Organisation aus dem geprüften Token, wo sie bekannt ist. Damit
 * gehört er zum Protokoll der Schule, und ihr Halt erfasst ihn. Ohne bekannte Organisation (gescheiterte oder abgewiesene
 * Anmeldung, Abmeldung durch den Anbieter, verworfene Claims, Sperre des ganzen Kontos) bleibt er im Protokoll der Plattform und fällt unter
 * keinen Halt einer Schule. Ältere Einträge ändern sich nicht.
 *
 * #472 (Architektur AI10): Lösen, abgewiesenes Lösen, Freigabe und die lokale Anmeldung eines verknüpften Kontos tragen die
 * Organisation nur, wenn sie in der Installation fest hinterlegt ist (`Federation::organizationUsing()`); sonst gehören sie zur
 * Plattform.
 *
 * @experimental
 */
final class FederationAudit
{
    public const EVENTS = ['login.succeeded', 'login.failed', 'identity.linked', 'identity.unlinked', 'identity.link_refused', 'logout.succeeded', 'step_up.succeeded', 'step_up.failed', 'claims.discarded', 'logout.by_provider', 'logout.rejected'];

    /** Schritt 2 des Bestandsabgleichs hat der Folgelauf von selbst bestätigt (Architektur KONZEPT-ANMELDUNG VK4 h). */
    public const AUTOMATIC = 'automatic';

    /** Eine Person hat gehaltene Läufe freigegeben und damit Schritt 2 bestätigt. */
    public const PERSON = 'person';

    /** Nicht feststellbar: Niemand entscheidet anstelle der Person. */
    public const UNKNOWN = 'unknown';

    /** Lösen und Klären von Verknüpfungen (#453). */
    public const LINK_EVENTS = ['identity.unlinked', 'identity.unlink_confirmed', 'identity.unlink_refused', 'identity.relink_released', 'identity.release_withdrawn', 'identity.ambiguous', 'identity.clarified', 'identity.account_kept', 'identity.link_confirmed', 'identity.new_account_allowed', 'identity.account_replaced', 'identity.redirect_released', 'identity.redirect_agreed', 'identity.redirect_confirmed'];

    /** Davon mit der fest hinterlegten Organisation der Installation (AI10). */
    private const FIXED_ORGANIZATION = ['identity.unlinked', 'identity.unlink_confirmed', 'identity.unlink_refused', 'identity.relink_released', 'identity.release_withdrawn', 'identity.account_kept', 'identity.link_confirmed', 'identity.new_account_allowed', 'identity.account_replaced', 'identity.redirect_released', 'identity.redirect_agreed', 'identity.redirect_confirmed'];

    /** Ereignisse aus Konten-Ereignissen von Ident (#184). */
    public const LIFECYCLE_EVENTS = [
        'account.locked_by_ident', 'account.deleted_by_ident', 'membership.removed_by_ident', 'organization.removed_by_ident',
        // Schritt 1 des Bestandsabgleichs und seine Aufhebung (#310); Schritt 2 nutzt die Namen oben mit `origin: reconciliation`
        'account.suspended_by_reconciliation', 'account.released_by_reconciliation',
        'membership.suspended_by_reconciliation', 'membership.released_by_reconciliation',
        // vom Modul absichtlich abgelehnt: Konto bzw. Zugehörigkeit bleibt offen (BA20, #496)
        'account.suspension_declined', 'membership.suspension_declined',
        // Meldung von Ident zu einer auf die lokale Anmeldung zurückgekehrten Organisation: nur vermerkt (AU4, #632)
        'account.deletion_ignored', 'membership.removal_ignored', 'organization.removal_ignored',
    ];

    /** Zulässige Zusatzangaben eines Ereignisses (feste Feldliste, Auflage Q4; nie ein Subjekt). */
    public const LIFECYCLE_DETAILS = ['origin' => ['reconciliation'], 'status' => ['unknown', 'removed', 'unassigned']];

    /**
     * @param  bool  $providerFactor  Zweiter Faktor vom Anbieter belegt (nur das Ergebnis, #353)
     * @param  string|null  $organizationId  Organisation aus dem geprüften Token von Ident; null, wenn unbekannt (#428)
     */
    public static function record(string $event, ?string $provider, ?string $accountId = null, ?string $reason = null, bool $providerFactor = false, ?string $organizationId = null): void
    {
        if (! in_array($event, self::EVENTS, true) || ! SecurityLog::installed()) {
            return;
        }
        $organizationId ??= in_array($event, self::FIXED_ORGANIZATION, true) ? Federation::fixedOrganization() : null;
        $details = ['method' => 'oidc'];
        if ($provider !== null) {
            $details['provider'] = $provider;
        }
        if ($providerFactor) {
            $details['factor'] = 'provider';
        }
        if ($reason !== null) {
            $details['reason'] = in_array($reason, FederationFailed::REASONS, true) ? $reason : 'malformed';
        }
        SecurityLog::record($event, $organizationId !== null && Str::isUuid($organizationId) ? $organizationId : null, $details, null, $accountId !== null && Str::isUuid($accountId) ? new Actor('user', $accountId) : Actor::system());
    }

    /**
     * Verknüpfung gelöst, Lösen abgewiesen, neue freigegeben oder Zeit mit mehreren Verknüpfungen (#453, VK7 und VK11). Feste
     * Feldliste: Ereignis, Konto als Ziel, handelnde Person, Anbieter, Weg, fester Code, Zeitraum, bei einer Änderung am Konto ihr
     * Anlass und auf dem Server die Geschäftsnummer (VK14), beim Bestandsabgleich die Art der Bestätigung (VK4 h). Nie die Identität. Betrifft ein Vorgang zwei Konten (VK4 d), steht je Konto ein
     * eigener Eintrag mit derselben Vorgangsnummer `case`: So nennt die Auskunft nur das eigene Konto, und das Löschen eines Kontos wirkt.
     *
     * @param  'self'|'management'|'operator'|'provider'|null  $by
     * @param  array{reason?: string, from?: string, until?: string, cause?: string, confirmation?: string, reference?: string, case?: string}  $extra
     * @param  'ok'|'denied'  $result
     */
    public static function link(string $event, ?string $provider, string $accountId, Actor $actor, ?string $by, array $extra = [], string $result = 'ok'): void
    {
        if (! in_array($event, self::LINK_EVENTS, true) || ! SecurityLog::installed()) {
            return;
        }
        $details = ['method' => 'oidc'] + array_filter(['provider' => $provider, 'by' => $by, 'reason' => $extra['reason'] ?? null, 'from' => $extra['from'] ?? null, 'until' => $extra['until'] ?? null,
            'cause' => $extra['cause'] ?? null, 'confirmation' => $extra['confirmation'] ?? null, 'reference' => $extra['reference'] ?? null, 'case' => $extra['case'] ?? null], fn (?string $value): bool => $value !== null);
        if ($actor->id !== null && ! Str::isUuid($actor->id)) {
            $actor = $actor->type === 'console' ? Actor::console() : Actor::system();
        }
        SecurityLog::step($event, ['type' => 'account', 'id' => $accountId], $result, in_array($event, self::FIXED_ORGANIZATION, true) ? Federation::fixedOrganization() : null, $details, null, $actor);
    }

    /** Hatte das Konto laut Protokoll einmal mehrere Verknüpfungen zum selben Anbieter (VK11)? */
    public static function wasAmbiguous(string $accountId): bool
    {
        return SecurityLog::installed() && Schema::hasColumn(SecurityLog::table(), 'target_id')
            && DB::table(SecurityLog::table())->where('action', 'identity.ambiguous')->where('target_type', 'account')->where('target_id', strtolower($accountId))->exists();
    }

    /**
     * Konten aus Ident (#184, Auflage Q4): Ausführung einer Sperre, Löschung oder Entfernung im Modul. Feste Feldliste:
     * Ereignis, Ziel (Konto- bzw. Organisations-ID), Ergebnis `ok`, Anbieter; handelnde Stelle ist das System. Nie das
     * Subjekt. Nach einer Löschung entfernt `SecurityLog::forget()` die Konto-ID sofort aus allen Einträgen (auch aus
     * diesem); es bleibt das Pseudonym `target_ref` (D3, F79).
     *
     * Zusatzangaben nur aus {@see LIFECYCLE_DETAILS} (Herkunft «Bestandsabgleich», Status); alles andere fällt weg.
     *
     * @param  'account'|'organization'  $targetType
     * @param  array<string, string>  $extra
     */
    public static function lifecycle(string $event, string $provider, string $targetType, string $targetId, ?string $organizationId = null, array $extra = []): void
    {
        if (! in_array($event, self::LIFECYCLE_EVENTS, true) || ! SecurityLog::installed()) {
            return;
        }
        $details = ['method' => 'oidc', 'provider' => $provider];
        foreach (self::LIFECYCLE_DETAILS as $key => $allowed) {
            if (isset($extra[$key]) && in_array($extra[$key], $allowed, true)) {
                $details[$key] = $extra[$key];
            }
        }
        SecurityLog::step($event, ['type' => $targetType, 'id' => $targetId], 'ok', $organizationId !== null && Str::isUuid($organizationId) ? $organizationId : null, $details, null, Actor::system());
    }
}
