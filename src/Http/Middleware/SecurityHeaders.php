<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\System\BrowserPermissions;
use EduKSX\Core\System\ContentPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Schutz-Kopfzeilen für alle Antworten (API-Standard C6, Plattform §6). Herkunft: Glossary bzw. sek-intranet.
 *
 * - Nur das Modul selbst darf sich einbetten (X-Frame-Options, CSP frame-ancestors) – gegen Clickjacking. Ausnahmen nennt das Modul je
 *   Seite mit den erlaubten Websites unter `eduksx.security_headers.embeddable_paths` (#659).
 * - Keine Plugins/Objekte, kein fremdes base, kein MIME-Raten, gekürzter Referrer, Geräte-Rechte aus, HSTS bei HTTPS.
 * - Mikrofon und Standort öffnet ein Modul nur für einzeln genannte Seiten ({@see BrowserPermissions}, #531, #562).
 * - Skripte, Stile, Bilder, Schriften, Verbindungen und Formulare nur vom Modul selbst, mit dem Einmalwert der Antwort oder aus
 *   genannten Quellen ({@see ContentPolicy}, #530, #659): ab Werk nur gemeldet, blockiert erst mit
 *   `eduksx.security_headers.content_policy` = `enforce`. Für Trusted Types gilt derselbe Weg mit `trusted_types`.
 *
 * @api
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $modes = ['content' => ContentPolicy::mode(), 'types' => ContentPolicy::mode('trusted_types')];
        if ($modes['content'] !== ContentPolicy::OFF) {
            Vite::useCspNonce();   // je Antwort neu, auch wenn der Prozess weiterläuft (Octane)
        }
        $response = $next($request);
        $headers = $response->headers;

        if (ContentPolicy::embedders($request) === []) {
            $headers->set('X-Frame-Options', 'SAMEORIGIN');
        } else {
            $headers->remove('X-Frame-Options');   // kennt keine einzelnen Websites; es gilt frame-ancestors
        }
        // erst jetzt lesen: Setzt das Modul einen eigenen Einmalwert, gilt dieser
        $rules = ['content' => ContentPolicy::content(Vite::cspNonce()), 'types' => ContentPolicy::trustedTypes()];
        $with = fn (string $mode): array => array_merge(...array_values(array_intersect_key($rules, array_filter($modes, fn (string $m): bool => $m === $mode))));
        if (SecureApiConsole::applies($request)) {
            $headers->set('Content-Security-Policy', SecureApiConsole::policy());   // API-Beschreibung (#606): strenger, immer erzwungen
        } else {
            $scripts = ContentPolicy::keepsScriptRule() ? array_filter($rules['content'], fn (string $rule): bool => str_starts_with($rule, 'script-src ')) : [];
            $headers->set('Content-Security-Policy', implode('; ', [...ContentPolicy::fixed($request), ...$with(ContentPolicy::ENFORCE), ...$scripts]));
            $report = [...$with(ContentPolicy::REPORT), ...($modes['content'] === ContentPolicy::REPORT ? [ContentPolicy::frames()] : [])];
            if ($report !== [] && ! $headers->has('Content-Security-Policy-Report-Only')) {
                $headers->set('Content-Security-Policy-Report-Only', implode('; ', $report));
            }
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
