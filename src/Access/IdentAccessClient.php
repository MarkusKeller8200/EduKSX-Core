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
 * Für die Vergabe im Modul ({@see ModuleRoles}, #509) fragt er ausserdem die Rollen genannter Personen ab und stösst einen Schritt
 * an. Deren Form beschreibt die OpenAPI von Ident; geprüft wird sie in {@see ModuleRoles}.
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

    /**
     * Rollen des eigenen Moduls für genannte Personen, im Namen der angemeldeten (Architektur KONZEPT-ROLLEN §8m VM8). Nichts davon
     * speichern oder protokollieren.
     *
     * @internal für {@see ModuleRoles}
     *
     * @param  list<string>  $subjects  Kennungen aus Ident, 1 bis 100
     * @return array<string, mixed>
     *
     * @throws IdentAccessFailed
     */
    public static function moduleRolePeople(string $organizationId, #[\SensitiveParameter] string $actor, #[\SensitiveParameter] array $subjects): array
    {
        return self::send('post', 'access/module-roles/people', ['organization_id' => self::organization($organizationId), 'actor' => $actor, 'subjects' => $subjects], null);
    }

    /**
     * Schritt an einer Rolle anstossen; ändert nichts, bis die Person ihn auf der Seite von Ident bestätigt (VM7).
     *
     * @internal für {@see ModuleRoles}
     *
     * @param  array<string, string>  $step  `actor`, `subject`, `role`, `action`, `return_path`, je nach Schritt `until` und `reason`
     * @return array{id: string, url: string}
     *
     * @throws IdentAccessFailed
     */
    public static function startModuleRoleStep(string $organizationId, #[\SensitiveParameter] array $step): array
    {
        $answer = self::send('post', 'access/module-roles/steps', ['organization_id' => self::organization($organizationId)] + $step, null, 201);
        $url = $answer['url'] ?? null;
        $parts = is_string($url) ? parse_url($url) : false;
        $own = parse_url((string) self::baseUrl());
        // nur zur Seite von Ident selbst weiterleiten, nie an eine fremde Adresse
        if (! is_string($url) || ! is_array($parts) || ! is_array($own) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || strtolower($parts['host'] ?? '') !== strtolower($own['host'] ?? '') || ($parts['port'] ?? 443) !== ($own['port'] ?? 443)
            || ! is_string($answer['id'] ?? null) || ! Str::isUuid($answer['id'])) {
            throw new IdentAccessFailed('Ident: Die Antwort zum Schritt hat nicht die erwartete Form.');
        }

        return ['id' => strtolower($answer['id']), 'url' => $url];
    }

    /**
     * Ausgang eines angestossenen Schritts; null, solange er offen ist.
     *
     * @internal für {@see ModuleRoles}
     *
     * @throws IdentAccessFailed
     */
    public static function moduleRoleOutcome(string $id): ?string
    {
        if (! Str::isUuid($id)) {
            throw new IdentAccessFailed('Ident: Ungültige Referenz des Schritts.');
        }
        $answer = self::send('get', 'access/module-roles/steps/'.strtolower($id), [], null);
        $outcome = $answer['outcome'] ?? null;
        if (! is_string($answer['id'] ?? null) || strtolower($answer['id']) !== strtolower($id) || ! in_array($answer['state'] ?? null, ['open', 'done'], true)
            || ($answer['state'] === 'done' && ! is_string($outcome))) {
            throw new IdentAccessFailed('Ident: Der Ausgang des Schritts hat nicht die erwartete Form.');
        }

        return $answer['state'] === 'done' ? $outcome : null;
    }

    /**
     * Lokal geführte Rollen als Vorschläge übergeben (KONZEPT-IDENT IA12, `spec/v2/access-proposals-request`), mit einem
     * eigenen Dienst-Token nur für diese Übergabe. Es entsteht noch kein Vorschlag: Die Person bestätigt auf der Seite von Ident.
     *
     * @internal für {@see RoleHandover}
     *
     * @param  list<array{sub: string, role: string, scopes: array<string, string>, valid_until?: string}>  $proposals
     * @return array{id: string, url: string}
     *
     * @throws IdentAccessFailed
     */
    public static function handOver(string $organizationId, string $nonce, #[\SensitiveParameter] array $proposals, #[\SensitiveParameter] string $token): array
    {
        $body = ['organization_id' => self::organization($organizationId), 'nonce' => $nonce, 'proposals' => $proposals];
        if (Schemas::errors('access-proposals-request', json_decode((string) json_encode($body)), 'v2') !== []) {
            throw new IdentAccessFailed('Ident: Die Übergabe entspricht nicht spec/v2/access-proposals-request.');
        }
        $answer = self::send('post', 'access/proposals', $body, 'access-proposals', 202, $token);
        if (strtolower((string) $answer['organization_id']) !== $body['organization_id'] || $answer['module'] !== Module::key()
            || ! hash_equals($nonce, (string) $answer['nonce']) || $answer['received'] !== count($proposals)) {
            throw new IdentAccessFailed('Ident: Die Antwort gehört nicht zu dieser Übergabe.');
        }

        return ['id' => (string) $answer['transfer_id'], 'url' => self::baseUrl().'/portal/uebernahme?transfer='.$answer['transfer_id']];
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
     * @param  string|null  $schema  Schema der Antwort; null, wenn der Aufrufer die Form prüft
     * @return array<string, mixed>
     */
    private static function send(string $method, string $path, #[\SensitiveParameter] array $data, ?string $schema, int $status = 200, #[\SensitiveParameter] ?string $token = null): array
    {
        $base = self::baseUrl();
        $token ??= self::token();
        if ($base === null || $token === null) {
            throw new IdentAccessFailed('Ident: Adresse (https) oder Dienst-Token fehlt (eduksx.access_state).');
        }
        try {
            $client = Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting();
            $response = $method === 'post' ? $client->asJson()->post("{$base}/api/v1/{$path}", $data) : $client->get("{$base}/api/v1/{$path}", $data);
        } catch (Throwable $e) {
            throw new IdentAccessFailed('Ident: nicht erreichbar ('.class_basename($e).').', null, true);
        }
        if ($response->status() !== $status) {
            throw new IdentAccessFailed('Ident: Antwort '.$response->status().'.', $response->status());
        }
        $data = json_decode($response->body());
        if (! is_object($data) || ($schema !== null && Schemas::errors($schema, $data, 'v2') !== [])) {
            throw new IdentAccessFailed($schema === null ? 'Ident: Die Antwort ist kein Objekt.' : "Ident: Die Antwort entspricht nicht spec/v2/{$schema}.");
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
