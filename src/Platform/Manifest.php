<?php

namespace EduKSX\Core\Platform;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Module;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Steckbrief des Moduls `GET /.well-known/eduksx-module.json` (Plattform S5, spec/v1/module-manifest.schema.json).
 * Werte aus config/eduksx.php (`module`, `version`, `manifest.*`); öffentlich, ohne Geheimnisse und ohne Hostnamen
 * (Adressen relativ zur Herkunft des Steckbriefs). Ein gültiges Berechtigungsmanifest nach Schema 2 (`eduksx.access`)
 * steht als `access` darin (E24, #344); Ident liest es als Register der Rechte.
 *
 * @api
 */
final class Manifest
{
    /** @return array<string, mixed> */
    public static function build(): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('eduksx.manifest', []);
        $urls = array_filter(array_merge([
            'up' => '/up',
            'health' => '/health',
        ], (array) ($config['urls'] ?? [])), fn ($v) => $v !== null && $v !== '');

        /** @var array<array-key, mixed> $access */
        $access = (array) config('eduksx.access', []);
        $legacy = AccessManifest::schema($access) === 1;   // bisheriges Modell (E32)
        $published = $legacy ? null : self::access($access);
        // Rollen nur aus dem bisherigen Modell oder einem gültigen Manifest nach Schema 2
        $roles = $legacy ? array_keys(Abilities::roles()) : (is_array($published['roles'] ?? null) ? array_keys($published['roles']) : []);

        $manifest = [
            'manifest_version' => '1',
            'module' => Module::key(),
            'name' => (string) ($config['name'] ?? Module::key()),
            'version' => Module::version(),
            'operation_mode' => $config['operation_mode'] ?? 'central',
            'api_versions' => array_values((array) ($config['api_versions'] ?? ['v1'])),
            'standards' => self::standards($config),
            'scopes_offered' => array_values((array) ($config['scopes_offered'] ?? [])),
            'scopes_required' => array_values((array) ($config['scopes_required'] ?? [])),
            // Rollen und Rechte aus `access` (KONZEPT-ROLLEN), sofern der Steckbrief sie nicht selbst nennt
            'roles' => array_values((array) (($config['roles'] ?? []) ?: $roles)),
            'abilities' => $legacy ? (Abilities::manifest() ?: null) : null,
            'access' => $published,
            'events_emitted' => array_values((array) ($config['events_emitted'] ?? [])),
            'events_consumed' => array_values((array) ($config['events_consumed'] ?? [])),
            'classification' => $config['classification'] ?? null,
            'urls' => $urls,
            'data_license' => $config['data_license'] ?? null,
            'ui' => $config['ui'] ?? null,
            'auth' => self::auth(),
        ];

        return array_filter($manifest, fn ($v) => $v !== null);
    }

    /**
     * Stand der Passkey-Durchsetzung (KONZEPT-ANMELDUNG §3d PD1, PD12; #413): nur mit Anmeldung über Ident, erzeugt aus
     * dem geltenden Stand der Instanz. Nie Fristen, Zahlen oder Zeitpunkte (PD10).
     *
     * @return array{passkey_enforcement: string}|null
     */
    private static function auth(): ?array
    {
        $stage = PasskeyEnforcement::published();

        return $stage !== null ? ['passkey_enforcement' => $stage] : null;
    }

    /**
     * Standards aus `manifest.standards` (sonst `Module::BASELINE`), ergänzt um die installierte Version von
     * eduksx/core als `core` (#140), sofern das Modul sie nicht selbst angibt.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function standards(array $config): array
    {
        $standards = (array) ($config['standards'] ?? Module::BASELINE);
        $core = Module::coreVersion();
        if ($core !== null && ! isset($standards['core'])) {
            $standards['core'] = $core;
        }

        return $standards;
    }

    /**
     * Berechtigungsmanifest für den Steckbrief (E24): nur ein gültiges nach Schema 2 (`AccessManifest::problems()`
     * leer), sonst keines (E32). `abilities` und `roles` stehen immer darin; leere Zuordnungen bleiben JSON-Objekte.
     *
     * Der Steckbrief ist öffentlich: `eduksx.access` gibt nur die Werkseinstellung des Moduls aus dem Code wieder. Werte
     * einer Instanz (aus `.env`, der Datenbank oder je Schule) gehören nie hinein, und `label` beschreibt nur eine
     * Funktion, nie Personen oder Organisationen (#344). Anpassungen der Schulen (Zuordnung, eigene Rollen) erscheinen
     * nicht.
     *
     * @param  array<array-key, mixed>  $access
     * @return array<string, mixed>|null
     */
    private static function access(array $access): ?array
    {
        if (! AccessManifest::isValid($access)) {
            return null;
        }
        $access['abilities'] ??= [];
        $access['roles'] ??= [];
        foreach (['abilities', 'roles', 'function_roles'] as $map) {
            if (array_key_exists($map, $access) && $access[$map] === []) {
                $access[$map] = new stdClass;
            }
        }

        /** @var array<string, mixed> $access */
        return $access;
    }

    /** @return list<string> Fehler gegen das Schema; leer, wenn gültig. */
    public static function errors(): array
    {
        return Schemas::errors('module-manifest', self::build());
    }

    public static function response(Request $request): SymfonyResponse
    {
        try {
            $json = (string) json_encode(self::build(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (QueryException|InvalidArgumentException $e) {
            // Stand der Durchsetzung nicht lesbar: nie ein falsches `off` und kein fehlendes Feld, sonst hört Ident auf zu
            // liefern (PD7); bei einem Fehler behält Ident den zuletzt gelesenen Stand
            report($e);

            return new Response('', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '60', 'X-Robots-Tag' => 'noindex']);
        }
        $etag = '"'.hash('sha256', $json).'"';
        $headers = ['Content-Type' => 'application/json', 'ETag' => $etag, 'Cache-Control' => 'public, max-age=300', 'X-Robots-Tag' => 'noindex'];
        $match = array_map('trim', explode(',', (string) $request->headers->get('If-None-Match', '')));
        if (in_array($etag, $match, true) || in_array('W/'.$etag, $match, true)) {
            return new Response('', 304, $headers);
        }

        return new Response($json, 200, $headers);
    }
}
