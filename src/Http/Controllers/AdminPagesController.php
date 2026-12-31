<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\PageAccess;
use EduKSX\Core\Admin\Sitemap;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\System\EnvironmentOverview;
use EduKSX\Core\System\SystemOverview;
use Illuminate\Http\Request;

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
}
