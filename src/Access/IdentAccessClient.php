<?php

namespace EduKSX\Core\Access;

use EduKSX\Core\Module;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ruft bei Ident ab, was der Core für das Rollenmodell braucht (docs/KONZEPT-ROLLEN.md «Abgrenzung Ident und Core»,
 * #159): den Sperr- und Sicherheitsversionsstand (E52, `spec/v2/access-state`) und die Herkunft einer Zuweisung (E53,
 * `spec/v2/access-assignment`). Angemeldet wird mit dem Dienst-Token des Moduls (S2); Adresse und Token stehen in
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

    /** Adresse und Token gesetzt, Adresse mit https? */
    public static function configured(): bool
    {
        return self::baseUrl() !== null && self::token() !== null;
    }

    /**
     * Stand einer Organisation: mit `$since` die Änderungen nach dieser Sicherheitsversion, ohne den vollständigen
     * Stand. Die Antwort entspricht `spec/v2/access-state` und gilt für diese Organisation und dieses Modul.
     *
     * @return array<string, mixed>
     *
     * @throws IdentAccessFailed
     */
    public static function state(string $organizationId, ?int $since = null): array
    {
        $query = ['organization_id' => self::organization($organizationId)];
        if ($since !== null) {
            $query['since'] = $since;
        }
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
    public static function platformState(?int $since = null): array
    {
        $query = ['context' => 'platform'];
        if ($since !== null) {
            $query['since'] = $since;
        }
        $state = self::get('access/state', $query, 'access-state');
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
        $base = self::baseUrl();
        $token = self::token();
        if ($base === null || $token === null) {
            throw new IdentAccessFailed('Ident: Adresse (https) oder Dienst-Token fehlt (eduksx.access_state).');
        }
        try {
            $response = Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting()->get("{$base}/api/v1/{$path}", $query);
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
