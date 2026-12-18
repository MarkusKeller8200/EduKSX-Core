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
    public const EVENTS = ['login.succeeded', 'login.failed', 'identity.linked', 'identity.unlinked', 'identity.link_refused'];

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
}
