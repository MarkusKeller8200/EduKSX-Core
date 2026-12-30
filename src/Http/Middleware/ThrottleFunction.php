<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drosselung je Funktion (#525): `eduksx.throttle:<name>,<je Minute>`, ohne Angabe 30 je Minute. Jeder Name hat einen eigenen
 * Zähler je Person, ohne Anmeldung je Adresse. Laravels `throttle:30,1` zählt dagegen alle so gedrosselten Routen zusammen:
 * Wer auf einer Seite zügig arbeitet, sperrt sich dort auch die anderen. Der Schlüssel im Cache ist pseudonym
 * ({@see PseudonymousKey}).
 *
 *     Route::post('begriffe/import', …)->middleware('eduksx.throttle:glossary-import,10');
 *
 * Module stellen ihrem Namen den Modulschlüssel voran; `eduksx-…` gehört dem Core. Routen mit demselben Namen teilen den Zähler.
 * Der Betrieb kann jede Grenze unter `eduksx.rate_limit.functions.<name>` anpassen.
 *
 * @experimental
 */
final class ThrottleFunction extends ThrottleRequests
{
    public const DEFAULT = 30;

    /**
     * @param  Request  $request
     * @param  string  $name  Name der Funktion: Kleinbuchstaben, Ziffern und Bindestriche
     * @param  int|string  $perMinute
     * @param  string  $prefix  ohne Wirkung, nur wegen der Signatur von Laravel
     */
    public function handle($request, Closure $next, $name = '', $perMinute = self::DEFAULT, $prefix = ''): Response
    {
        if (preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/', $name) !== 1) {
            throw new InvalidArgumentException('Drosselung: Name der Funktion fehlt oder ist ungültig (Kleinbuchstaben, Ziffern, Bindestriche), z. B. eduksx.throttle:glossary-import,10.');
        }
        $configured = config('eduksx.rate_limit.functions.'.$name);
        $limit = is_numeric($configured) ? (int) $configured : (is_numeric($perMinute) ? (int) $perMinute : 0);
        if ($limit < 1) {
            throw new InvalidArgumentException("Drosselung «{$name}»: Die Grenze ist eine Zahl ab 1.");
        }
        $user = $request->user();
        $by = $user instanceof Authenticatable
            ? 'user:'.PseudonymousKey::of($name, (string) $user->getAuthIdentifier())
            : 'ip:'.PseudonymousKey::of($name, (string) $request->ip());

        return $this->handleRequest($request, $next, [(object) [
            'key' => 'eduksx-throttle:'.$name.':'.$by, 'maxAttempts' => $limit, 'decaySeconds' => 60, 'afterCallback' => null, 'responseCallback' => null,
        ]]);
    }
}
