<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Str;

/**
 * Anmeldung über OIDC im Sicherheitsprotokoll (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regel 10, Auflagen P4 und P7;
 * #220). Feste Feldliste: Ereignis, Zeitpunkt (vom Protokoll), Anbieter, interne Konto-ID (als handelnde Person),
 * Fehlercode. Nie das Subjekt, eine E-Mail-Adresse, ein Token, `sid`, `amr` oder Rohmeldungen des Anbieters. Schreibt
 * nur, wenn die Tabelle des Sicherheitsprotokolls angelegt ist. Aufbewahrung: Frist des Sicherheitsprotokolls (1 Jahr,
 * DB-E15); eine eigene Frist für das Anmeldeprotokoll (AN6) entscheidet die projektverantwortliche Person. Die Konto-ID
 * steht nur als handelnde Person im Protokoll, wenn sie eine UUID ist (Spalte `actor_id`, DB-Standard); sonst ohne Person.
 *
 * @experimental
 */
final class FederationAudit
{
    public const EVENTS = ['login.succeeded', 'login.failed', 'identity.linked', 'identity.unlinked', 'identity.link_refused', 'claims.discarded', 'step_up.succeeded', 'step_up.failed'];

    /** Ereignisse aus Konten-Ereignissen von Ident (#184). */
    public const LIFECYCLE_EVENTS = ['account.locked_by_ident', 'account.deleted_by_ident', 'membership.removed_by_ident', 'organization.removed_by_ident'];

    public static function record(string $event, ?string $provider, ?string $accountId = null, ?string $reason = null): void
    {
        if (! in_array($event, self::EVENTS, true) || ! SecurityLog::installed()) {
            return;
        }
        $details = ['method' => 'oidc'];
        if ($provider !== null) {
            $details['provider'] = $provider;
        }
        if ($reason !== null) {
            $details['reason'] = in_array($reason, FederationFailed::REASONS, true) ? $reason : 'malformed';
        }
        SecurityLog::record($event, null, $details, null, $accountId !== null && Str::isUuid($accountId) ? new Actor('user', $accountId) : Actor::system());
    }

    /**
     * Konten aus Ident (#184, Auflage Q4): Ausführung einer Sperre, Löschung oder Entfernung im Modul. Feste Feldliste:
     * Ereignis, Ziel (Konto- bzw. Organisations-ID), Ergebnis `ok`, Anbieter; handelnde Stelle ist das System. Nie das
     * Subjekt. Nach einer Löschung entfernt `SecurityLog::forget()` die Konto-ID sofort aus allen Einträgen (auch aus
     * diesem); es bleibt das Pseudonym `target_ref` (D3, F79).
     *
     * @param  'account'|'organization'  $targetType
     */
    public static function lifecycle(string $event, string $provider, string $targetType, string $targetId, ?string $organizationId = null): void
    {
        if (! in_array($event, self::LIFECYCLE_EVENTS, true) || ! SecurityLog::installed()) {
            return;
        }
        SecurityLog::step($event, ['type' => $targetType, 'id' => $targetId], 'ok', $organizationId !== null && Str::isUuid($organizationId) ? $organizationId : null, ['method' => 'oidc', 'provider' => $provider], null, Actor::system());
    }
}
