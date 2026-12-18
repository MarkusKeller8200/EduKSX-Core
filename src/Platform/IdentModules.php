<?php

namespace EduKSX\Core\Platform;

use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\TokenSet;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Modulliste aus Ident für die Kopfzeile (Plattform S7 Stufe 2, Core #232; EduKSX-Architektur `PLAN-S3-S6-S7` §3,
 * Entscheid 18.12.2026): einmal bei der Anmeldung mit dem Access-Token dieser Anmeldung abgerufen, das danach verworfen
 * wird (P3). Die Liste liegt in der serverseitigen Sitzung der Person, zusammen mit der Organisation, bis die Sitzung
 * endet (Abmeldung, Sperre, Ablauf) oder eine neue Anmeldung sie ersetzt. Ein Entzug zeigt sich darum erst nach der
 * nächsten Anmeldung; das Zielmodul prüft den Zugriff selbst.
 *
 * - Nur beim Anbieter `eduksx.federation.ident_provider` und nur mit `eduksx.modules_from_ident.url` (https).
 * - Antwort geprüft gegen spec/v1/me-modules, Organisation muss passen; je Eintrag nur Schlüssel, Name, Adresse, Symbol.
 * - Fällt Ident aus oder ist die Antwort ungültig, bleibt keine Liste in der Sitzung: Kopfzeile aus `eduksx.modules`
 *   (Stufe 1, Z2). Die Anmeldung scheitert nie daran.
 * - Protokoll nur `eduksx.modules.ident_failed` mit Grund-Code; nie Token, Organisation, Person oder Antworttext (N5).
 *
 * @experimental seit #232
 */
final class IdentModules
{
    /**
     * Schlüssel in der Sitzung: `['organization' => SHA-256 der Organisations-ID, 'modules' => list<…>]`. Die
     * Organisation steht nur als Vergleichswert in der Sitzung, nie als UUID (Auflage Q7 aus #184).
     */
    public const SESSION = 'eduksx.modules.ident';

    public const REASONS = ['unreachable', 'status', 'invalid'];

    public static function url(): ?string
    {
        $url = config('eduksx.modules_from_ident.url');

        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? rtrim($url, '/') : null;
    }

    /** Alte Liste verwerfen (vor jeder neuen Anmeldung, Auflage N4). */
    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION);
    }

    /**
     * Nach erfolgreicher Anmeldung abrufen und in der (schon erneuerten) Sitzung ablegen. Ohne Token, Organisation oder
     * Adresse geschieht nichts.
     */
    public static function refresh(Session $session, Identity $identity, #[\SensitiveParameter] TokenSet $tokens): void
    {
        self::forget($session);
        try {
            self::fetch($session, $identity, $tokens);
        } catch (Throwable) {
            // nie an den Handler: Argumente und Texte könnten Token oder Organisation enthalten (Auflage N5)
            self::forget($session);
            self::failed('invalid');
        }
    }

    private static function fetch(Session $session, Identity $identity, #[\SensitiveParameter] TokenSet $tokens): void
    {
        $url = self::url();
        $token = $tokens->accessToken;
        $organization = $identity->organizationId;
        if ($url === null || $token === null || $organization === null || $identity->provider !== config('eduksx.federation.ident_provider')) {
            return;
        }
        // 1 bis 2 Sekunden: 0 hiesse bei Guzzle «ohne Zeitlimit», und die Anmeldung soll nie lange warten
        $timeout = max(1, min(2, (int) config('eduksx.modules_from_ident.timeout', 2)));
        try {
            $response = Http::acceptJson()->withToken($token)
                ->timeout($timeout)->connectTimeout($timeout)
                ->withoutRedirecting()
                ->get($url.'/api/v1/me/modules', ['organization' => $organization]);
        } catch (Throwable) {
            self::failed('unreachable');

            return;
        }
        if ($response->status() !== 200) {
            self::failed('status');

            return;
        }
        $body = $response->body();
        $data = strlen($body) <= 65536 ? json_decode($body) : null;
        if (! $data instanceof \stdClass || Schemas::errors('me-modules', $data) !== [] || ($data->organization ?? null) !== $organization) {
            self::failed('invalid');

            return;
        }
        $session->put(self::SESSION, [
            'organization' => hash('sha256', $organization),
            'modules' => ModuleList::sanitize(json_decode((string) json_encode($data->modules), true) ?? []),
        ]);
    }

    /**
     * Liste aus der Sitzung, wenn sie zur aktuellen Organisation passt; ohne aktuelle Organisation oder bei einer anderen
     * null (dann Stufe 1, Plan M9).
     *
     * @return list<array{module: string, name: string, url: string, icon?: string}>|null
     */
    public static function fromSession(?Session $session, ?string $organizationId): ?array
    {
        $stored = $session?->get(self::SESSION);
        if (! is_array($stored) || ! is_array($stored['modules'] ?? null)) {
            return null;
        }
        if ($organizationId === null || ! hash_equals((string) ($stored['organization'] ?? ''), hash('sha256', strtolower($organizationId)))) {
            return null;
        }

        return ModuleList::sanitize($stored['modules']);
    }

    private static function failed(string $reason): void
    {
        Log::warning('eduksx.modules.ident_failed', ['reason' => $reason]);
    }
}
