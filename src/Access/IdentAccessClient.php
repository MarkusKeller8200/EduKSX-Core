<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Module;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ruft bei Ident ab, was der Core für das Rollenmodell braucht (docs/KONZEPT-ROLLEN.md «Abgrenzung Ident und Core»,
 * #159): den Sperr- und Sicherheitsversionsstand (E52, `spec/v2/access-state`) und die Herkunft einer Zuweisung (E53,
 * `spec/v2/access-assignment`) und die Besetzung als Stufe (IA8, `spec/v2/access-staffing`, #320, #339). Angemeldet wird mit dem Dienst-Token des Moduls (S2); Adresse und Token stehen in
 * `eduksx.access_state.ident_url` und `eduksx.access_state.token` (Umgebung, nie im Repository).
 *
 * Jede Antwort wird gegen ihr Schema geprüft und muss zur Anfrage passen (Organisation, Modul, Zuweisung). Alles
 * andere ist ein Fehler (`IdentAccessFailed`), und der Aufrufer verweigert (R34). Fehlermeldungen nennen keine IDs
 * von Personen und nie das Token. Die Antworten werden hier nicht zwischengespeichert.
 *
 * @experimental
 */
final class IdentAccessClient
{
    /** Sekunden bis zum Abbruch eines Aufrufs; der Abgleich läuft jede Minute erneut. */
    public const TIMEOUT = 5;

    /** Sekunden, die `generated_at` der Besetzung höchstens abweichen darf (IA8). */
    public const STAFFING_MAX_AGE = 60;

    /** Adresse und Token gesetzt, Adresse mit https? */
    public static function configured(): bool
    {
        return self::baseUrl() !== null && self::token() !== null;
    }

    /**
     * Stand einer Organisation: mit `$since` die Änderungen nach dieser Sicherheitsversion, ohne den vollständigen
     * Stand. Die Antwort entspricht `spec/v2/access-state` und gilt für diese Organisation und dieses Modul.
     *
     * @param  bool  $released  auch den freigegebenen Stand der Rechte verlangen (Architektur KONZEPT-ROLLEN §8k FS2)
     * @return array<string, mixed>
     *
     * @throws IdentAccessFailed
     */
    public static function state(string $organizationId, ?int $since = null, bool $released = false): array
    {
        $query = ['organization_id' => self::organization($organizationId)] + self::options($since, $released);
        $state = self::get('access/state', $query, 'access-state');
        if (strtolower((string) ($state['organization_id'] ?? '')) !== $query['organization_id'] || $state['module'] !== Module::key()) {
            throw new IdentAccessFailed('Ident: Der Sperrstand gilt nicht für die angefragte Organisation und dieses Modul.');
        }

        return $state;
    }

    /**
     * Stand der Plattform für dieses Modul (E62): wie {@see state()}, mit `context=platform` und ohne Organisation.
     *
     * @return array<string, mixed>
     *
     * @throws IdentAccessFailed
     */
    public static function platformState(?int $since = null, bool $released = false): array
    {
        $state = self::get('access/state', ['context' => 'platform'] + self::options($since, $released), 'access-state');
        if (($state['context'] ?? null) !== 'platform' || $state['module'] !== Module::key()) {
            throw new IdentAccessFailed('Ident: Der Sperrstand gilt nicht für die Plattform und dieses Modul.');
        }

        return $state;
    }

    /**
     * Herkunft einer Zuweisung aus dem Claim (Erklärung, Geltungsbereiche `pupil` und `relation`, die nie im Token
     * stehen). Die Antwort entspricht `spec/v2/access-assignment`. Ident protokolliert jeden Abruf.
     *
     * @return array<string, mixed>
     *
     * @throws IdentAccessFailed
     */
    public static function assignment(string $organizationId, string $assignmentId): array
    {
        if ($assignmentId === '' || strlen($assignmentId) > 255 || preg_match('/^[A-Za-z0-9_][A-Za-z0-9._:-]*$/', $assignmentId) !== 1) {
            throw new IdentAccessFailed('Ident: Ungültige Zuweisungs-ID.');
        }
        $organizationId = self::organization($organizationId);
        $assignment = self::get('access/assignments/'.rawurlencode($assignmentId), ['organization_id' => $organizationId], 'access-assignment');
        if (strtolower((string) $assignment['organization_id']) !== $organizationId || $assignment['module'] !== Module::key() || $assignment['assignment'] !== $assignmentId) {
            throw new IdentAccessFailed('Ident: Die Herkunft gilt nicht für die angefragte Zuweisung, Organisation und dieses Modul.');
        }

        return $assignment;
    }

    /**
     * Besetzung als Stufe (KONZEPT-IDENT IA8, `spec/v2/access-staffing`; KONZEPT-ROLLEN EA6–EA8, HI6): Haben in der
     * Organisation keine, eine oder mehrere Personen eine dieser Modulrollen bzw. das Recht `access.audit.hold`, und
     * hat in den letzten 30 Tagen ein Konto sie verloren? Die Anfrage nennt kein Konto, keine Ressource, keinen
     * Datensatz und keine Geschäftsnummer. Die Antwort muss Organisation, Modul und Einmalwert der Anfrage nennen und
     * frisch sein; sie wird nie gespeichert. Jede Abweichung ist ein Fehler (`IdentAccessFailed`), und der Aufrufer
     * verweigert.
     *
     * @param  array{roles: list<string>}|array{rights: list<string>}  $what  genau eines von `roles` oder `rights`
     * @return array{level: string, withdrawn_30d: bool}
     *
     * @throws IdentAccessFailed
     */
    public static function staffing(string $organizationId, array $what, string $nonce): array
    {
        $body = ['organization_id' => self::organization($organizationId), 'nonce' => $nonce, ...$what];
        // genau eines von `roles` oder `rights` prüft das Schema der Anfrage (oneOf)
        if (Schemas::errors('access-staffing-request', json_decode((string) json_encode($body)), 'v2') !== []) {
            throw new IdentAccessFailed('Ident: Die Anfrage zur Besetzung entspricht nicht spec/v2/access-staffing-request.');
        }
        $answer = self::send('post', 'access/staffing', $body, 'access-staffing');
        $generated = is_string($answer['generated_at'] ?? null) ? strtotime($answer['generated_at']) : false;
        $age = $generated === false ? null : CarbonImmutable::now('UTC')->getTimestamp() - $generated;
        if (strtolower((string) $answer['organization_id']) !== $body['organization_id'] || $answer['module'] !== Module::key()
            || ! hash_equals($nonce, (string) $answer['nonce']) || $age === null || abs($age) > self::STAFFING_MAX_AGE) {
            throw new IdentAccessFailed('Ident: Die Besetzung gilt nicht für diese Anfrage, Organisation und dieses Modul oder ist nicht frisch.');
        }

        return ['level' => (string) $answer['level'], 'withdrawn_30d' => $answer['withdrawn_30d'] === true];
    }

    /** @return array<string, int> */
    private static function options(?int $since, bool $released): array
    {
        return ($since === null ? [] : ['since' => $since]) + ($released ? ['released' => 1] : []);
    }

    private static function organization(string $organizationId): string
    {
        if (! Str::isUuid($organizationId)) {
            throw new IdentAccessFailed('Ident: Ungültige Organisation.');
        }

        return strtolower($organizationId);
    }

    /**
     * @param  array<string, int|string>  $query
     * @return array<string, mixed>
     */
    private static function get(string $path, array $query, string $schema): array
    {
        return self::send('get', $path, $query, $schema);
    }

    /**
     * @param  'get'|'post'  $method
     * @param  array<string, mixed>  $data  Abfrage (GET) bzw. JSON-Inhalt (POST)
     * @return array<string, mixed>
     */
    private static function send(string $method, string $path, array $data, string $schema): array
    {
        $base = self::baseUrl();
        $token = self::token();
        if ($base === null || $token === null) {
            throw new IdentAccessFailed('Ident: Adresse (https) oder Dienst-Token fehlt (eduksx.access_state).');
        }
        try {
            $client = Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting();
            $response = $method === 'post' ? $client->asJson()->post("{$base}/api/v1/{$path}", $data) : $client->get("{$base}/api/v1/{$path}", $data);
        } catch (Throwable $e) {
            throw new IdentAccessFailed('Ident: nicht erreichbar ('.class_basename($e).').');
        }
        if ($response->status() !== 200) {
            throw new IdentAccessFailed('Ident: Antwort '.$response->status().'.');
        }
        $data = json_decode($response->body());
        if (! is_object($data) || Schemas::errors($schema, $data, 'v2') !== []) {
            throw new IdentAccessFailed("Ident: Die Antwort entspricht nicht spec/v2/{$schema}.");
        }

        /** @var array<string, mixed> */
        return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function baseUrl(): ?string
    {
        $url = config('eduksx.access_state.ident_url');

        return is_string($url) && str_starts_with($url, 'https://') ? rtrim($url, '/') : null;
    }

    private static function token(): ?string
    {
        $token = config('eduksx.access_state.token');

        return is_string($token) && $token !== '' ? $token : null;
    }
}
