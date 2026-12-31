<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Spam\SpamGuard;
use EduKSX\Core\System\BrowserPermissions;
use EduKSX\Core\System\ScriptPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Schutz-Kopfzeilen für alle Antworten (API-Standard C6, Plattform §6). Herkunft: Glossary bzw. sek-intranet.
 *
 * - Nur das Modul selbst darf sich einbetten (X-Frame-Options, CSP frame-ancestors) – gegen Clickjacking.
 * - Keine Plugins/Objekte, kein fremdes base, kein MIME-Raten, gekürzter Referrer, Geräte-Rechte aus, HSTS bei HTTPS.
 * - Was ein Modul einbettet, ergänzt es über config('eduksx.security_headers.frame_src'); ist der Spam-Schutz
 *   Turnstile aktiv, kommt dessen Quelle von selbst dazu (#97).
 * - Mikrofon und Standort öffnet ein Modul nur für einzeln genannte Seiten ({@see BrowserPermissions}, #531, #562).
 * - Skripte nur vom Modul selbst oder mit dem Einmalwert der Antwort ({@see ScriptPolicy}, #530): ab Werk nur gemeldet, blockiert
 *   erst mit `eduksx.security_headers.script_policy` = `enforce`.
 *
 * @api
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = ScriptPolicy::mode();
        if ($mode !== ScriptPolicy::OFF) {
            Vite::useCspNonce();   // je Antwort neu, auch wenn der Prozess weiterläuft (Octane)
        }
        $response = $next($request);
        $headers = $response->headers;

        /** @var list<string> $frames */
        $frames = array_values(array_unique([...(array) config('eduksx.security_headers.frame_src', ["'self'"]), ...SpamGuard::frameSources()]));
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        // erst jetzt lesen: Setzt das Modul einen eigenen Einmalwert, gilt dieser
        $scripts = $mode !== ScriptPolicy::OFF ? ScriptPolicy::directive(Vite::cspNonce(), SpamGuard::frameSources()) : null;
        $headers->set('Content-Security-Policy', implode('; ', [
            "frame-ancestors 'self'",
            'frame-src '.implode(' ', $frames),
            "object-src 'none'",
            "base-uri 'self'",
            ...($scripts !== null && $mode === ScriptPolicy::ENFORCE ? [$scripts] : []),
        ]));
        if (SecureApiConsole::applies($request)) {
            $headers->set('Content-Security-Policy', SecureApiConsole::policy());   // API-Beschreibung (#606): strenger, immer erzwungen
        } elseif ($scripts !== null && $mode === ScriptPolicy::REPORT && ! $headers->has('Content-Security-Policy-Report-Only')) {
            $headers->set('Content-Security-Policy-Report-Only', $scripts);
        }
        $headers->set('X-Content-Type-Options', 'nosniff');
        if (! $headers->has('Referrer-Policy')) {   // strengere Vorgabe einer Route bleibt (z. B. no-referrer bei OIDC)
            $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $headers->set('Permissions-Policy', BrowserPermissions::header($request));
        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', (string) config('eduksx.security_headers.hsts'));
        }

        return $response;
    }
}
