<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\LogoutToken;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Abmeldung vom Anbieter annehmen (OpenID Connect Back-Channel Logout 1.0 §2.5 bis §2.8; #415):
 * `POST {präfix}/{anbieter}/abmeldung` (`eduksx.federation.backchannel-logout`) mit dem Feld `logout_token`. Ohne
 * Sitzung, Cookie und CSRF-Schutz: Der Aufruf kommt vom Anbieter und weist sich mit der Signatur aus.
 *
 * Antwort 200, auch wenn das Modul die Person nicht kennt (das verrät nichts über Konten); 400 bei einem ungültigen,
 * wiederholten oder nicht ausführbaren Token, immer mit demselben Text. Gebremst werden nur ungültige Tokens je Adresse,
 * und erst nach der Prüfung: Eine echte Abmeldung kommt immer an, auch wenn hinter einem Proxy alle dieselbe Adresse haben.
 *
 * @experimental
 */
final class BackChannelLogoutController
{
    private const FAILURES_PER_MINUTE = 30;

    /** Fehler, die nicht am Absender liegen oder nach einer gültigen Signatur kommen: zählen nicht als Fehlversuch. */
    private const NOT_COUNTED = ['replayed', 'logout_failed', 'discovery_failed', 'jwks_failed'];

    public function __invoke(Request $request, string $provider): JsonResponse
    {
        $config = Federation::provider($provider) ?? abort(404);
        $limit = 'eduksx-federation-backchannel:'.PseudonymousKey::of('eduksx-federation-backchannel', (string) $request->ip());
        try {
            $token = $request->request->get('logout_token');
            if (! is_string($token) || $token === '') {
                throw FederationFailed::because('malformed');
            }
            $accountId = FederatedSessions::receive($config, LogoutToken::verify($config, $token));
        } catch (Throwable $e) {
            if (! $e instanceof FederationFailed) {
                report($e);   // z. B. Datenbank nicht da: die Abmeldung ist gescheitert, der Anbieter erfährt es mit 400
            }
            $reason = $e instanceof FederationFailed ? $e->reason : 'logout_failed';
            if (! in_array($reason, self::NOT_COUNTED, true)) {
                if (RateLimiter::tooManyAttempts($limit, self::FAILURES_PER_MINUTE)) {
                    return self::answer(['error' => 'temporarily_unavailable'], 429)->header('Retry-After', (string) RateLimiter::availableIn($limit));
                }
                RateLimiter::hit($limit, 60);
            }
            // gleiche Fehler in kurzer Folge nur einmal, sonst füllt ein Angreifer das Protokoll
            if (Cache::add('eduksx.federation.backchannel.'.$config->key.'.'.$reason, 1, 300)) {
                FederationAudit::record('logout.rejected', $config->key, null, $reason);
            }

            return self::answer(['error' => 'invalid_request'], 400);
        }
        if ($accountId !== null) {
            FederationAudit::record('logout.by_provider', $config->key, $accountId);
        }

        return self::answer([], 200);
    }

    /** @param  array<string, string>  $body */
    private static function answer(array $body, int $status): JsonResponse
    {
        return response()->json((object) $body, $status)->header('Cache-Control', 'no-store');
    }
}
