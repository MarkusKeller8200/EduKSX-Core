<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\ApiDescription;
use EduKSX\Core\Admin\DatabaseSchema;
use EduKSX\Core\Admin\PageAccess;
use EduKSX\Core\Admin\Sitemap;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\System\EnvironmentOverview;
use EduKSX\Core\System\SystemOverview;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Daten der gemeinsamen Administrationsseiten (#600). Recht, zweiter Faktor und `no-store` prüft die Middleware
 * `eduksx.admin-page`; die Ansicht nennt das Modul ({@see AdminPages::renderUsing()}).
 *
 * @internal
 */
final class AdminPagesController
{
    public function access(Request $request): mixed
    {
        return AdminPages::render('access', ['access' => PageAccess::toArray($request)], $request);
    }

    public function sitemap(Request $request): mixed
    {
        return AdminPages::render('sitemap', ['sitemap' => Sitemap::toArray($request)], $request);
    }

    public function system(Request $request): mixed
    {
        return AdminPages::render('system', ['system' => SystemOverview::page()], $request);
    }

    /** Zuerst der Eintrag im Sicherheitsprotokoll, dann die Anzeige (#604, ADS10); ohne Protokoll keine Anzeige. */
    public function environment(Request $request): mixed
    {
        abort_unless(SecurityLog::installed(), 503);
        $account = $request->user()?->getAuthIdentifier();
        abort_unless(is_string($account) || is_int($account), 403);   // ohne Person kein Eintrag, also keine Anzeige
        $rows = EnvironmentOverview::page();
        SecurityLog::step('system.environment_viewed', null, 'ok', null, ['variables' => count($rows)], actor: new Actor('user', (string) $account));

        return AdminPages::render('environment', ['environment' => $rows, 'config_cached' => app()->configurationIsCached()], $request);
    }

    public function schema(Request $request): mixed
    {
        return AdminPages::render('schema', ['schema' => DatabaseSchema::toArray(), 'public' => false], $request);
    }

    /** Ohne Anmeldung, nur mit den freigegebenen Tabellen (#605, ADS12). */
    public function publicSchema(Request $request): mixed
    {
        return AdminPages::render('schema', ['schema' => DatabaseSchema::toArray(public: true), 'public' => true], $request);
    }

    public function api(Request $request): mixed
    {
        return self::console($request, 'view', true);
    }

    public function apiSwagger(Request $request): mixed
    {
        return self::console($request, 'swagger_view', true);
    }

    public function apiSpec(): Response
    {
        return self::json(ApiDescription::spec(true), true);
    }

    public function apiPostman(): Response
    {
        return self::json(ApiDescription::postman(true), true, 'postman_collection');
    }

    public function publicApi(Request $request): mixed
    {
        return self::console($request, 'view', false);
    }

    public function publicApiSwagger(Request $request): mixed
    {
        return self::console($request, 'swagger_view', false);
    }

    public function publicApiSpec(): Response
    {
        return self::json(ApiDescription::spec(), false);
    }

    public function publicApiPostman(): Response
    {
        return self::json(ApiDescription::postman(), false, 'postman_collection');
    }

    /** Scalar oder Swagger UI: nur Adressen und Schalter; die Einstellungen beider Darstellungen setzt `api-console.js`. */
    private static function console(Request $request, string $view, bool $full): mixed
    {
        $name = $full ? 'eduksx.admin.api' : 'eduksx.api';

        return AdminPages::render('api', ['api' => [
            'viewer' => $view === 'view' ? 'scalar' : 'swagger',
            'full' => $full,
            'write' => AdminPages::apiWrites(),
            'spec_url' => route($name.'.spec', [], false),
            'postman_url' => route($name.'.postman', [], false),
            'scalar_url' => route($full ? $name : $name.'.docs', [], false),
            'swagger_url' => route($name.'.swagger', [], false),
        ]], $request, $view);
    }

    /** @param  stdClass|array<string, mixed>  $data */
    private static function json(stdClass|array $data, bool $full, ?string $download = null): Response
    {
        return response()->json($data, 200, [
            'Cache-Control' => $full ? 'no-store, private' : 'public, max-age=300',
            ...($full ? [] : ['Access-Control-Allow-Origin' => '*']),
            ...($download !== null ? ['Content-Disposition' => 'attachment; filename="eduksx-'.Module::key().'.'.$download.'.json"'] : []),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
