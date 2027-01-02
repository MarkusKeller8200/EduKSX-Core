<?php

namespace EduKSX\Core\Admin;

use Closure;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Disclosure\PersonalData;
use EduKSX\Core\Module;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Trash\Trash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Gemeinsame Seiten für Administration, System und Entwicklung (Architektur KONZEPT-ADMINSEITEN, #600). Der Core liefert Route,
 * Prüfung des Rechts, Daten und Menüeintrag; die Oberfläche baut das Modul mit `@eduksx/ui` (ADE6). Ab Werk ist jede Seite aus:
 * Ohne Schalter gibt es weder Route noch Menüeintrag (ADS2).
 *
 *     // config/eduksx.php
 *     'admin_pages' => [
 *         'middleware' => ['web', 'auth', 'eduksx.ident-claims'],
 *         'pages' => [
 *             'system' => ['enabled' => true, 'ability' => 'system.read', 'view' => 'admin/system'],
 *         ],
 *     ],
 *
 *     // Service-Provider des Moduls: Wie wird aus dem Namen der Ansicht eine Antwort? Ohne Angabe gilt Blade.
 *     AdminPages::renderUsing(fn (string $view, array $data) => Inertia::render($view, $data));
 *
 * Regeln:
 *
 * - Jede Seite verlangt ein Recht aus dem Manifest, nie eine Rolle (ADS1). Menü, Route und Sitemap prüfen dasselbe Recht. Fehlt
 *   es im Manifest, die Ansicht oder die Anmeldung in der Middleware, hält der Start an.
 * - Seiten zur ganzen Instanz ({@see INSTANCE}) sieht auf Instanzen mit mehreren Organisationen nur der Betrieb (ADS15): Ihr Recht
 *   gilt dann im Kontext `platform`. Ein Recht der Organisation ist nur zulässig, wenn das Modul mit `single_organization` =>
 *   true festhält, dass die Instanz genau eine Organisation führt.
 * - Verlangt das Recht (`step_up`) oder die Seite ({@see STEP_UP}) den zweiten Faktor, braucht der Aufruf eine frische Bestätigung.
 * - Antworten werden nie zwischengespeichert (`no-store`).
 * - «Umgebungsvariablen» (#604) hat zusätzlich ein eigenes Recht, das keine Rolle von selbst erhält (ADS11), und jeder Aufruf steht im
 *   Sicherheitsprotokoll, ohne Werte (ADS10). Ohne Protokoll antwortet die Seite mit 503. Mit Inertia ist der Verlauf im Browser
 *   verschlüsselt; bei einer anderen Technik sorgt das Modul dafür.
 * - «Datenbankschema» (#605) lässt sich mit `public_path` und `public_tables` zusätzlich ohne Anmeldung zeigen, dann nur mit den
 *   einzeln genannten Tabellen des Fachs ({@see DatabaseSchema}).
 * - «API» (#606) zeigt die vollständige Beschreibung mit Scalar und Swagger UI. Dazu kommen ohne Anmeldung `/api/docs`, `/api/swagger`,
 *   `/api/openapi.json` und `/api/postman.json` nur mit öffentlichen Operationen ({@see ApiDescription}). Die Kopfzeilen dieser Seiten
 *   lassen keine Anfrage an fremde Server zu; `resources/js/api-console.js` richtet beide Darstellungen sicher ein (ADS14).
 *
 * - Die Seiten der Etappen 2 bis 4 ({@see CONTENT}, #679 bis #681) haben zusätzlich Schritte: `POST <Adresse>/<Schritt>`, Route
 *   `eduksx.admin.<Seite>.<Schritt>`, mit frischer Bestätigung. Mit `Accept: application/json` kommt das Ergebnis als JSON, sonst führt der
 *   Schritt auf die Seite zurück. Was nur einmal erscheint (Token, Code), steht allein in dieser Antwort, nie in der Sitzung.
 *
 * @experimental
 */
final class AdminPages
{
    public const ADMINISTRATION = 'administration';

    public const SYSTEM = 'system';

    public const DEVELOPER = 'developer';

    /** Die drei Gruppen in der Reihenfolge des Menüs (ADE2); Texte in `eduksx::admin.groups`. */
    public const GROUPS = [self::ADMINISTRATION, self::SYSTEM, self::DEVELOPER];

    /** Seite → Gruppe und Adresse ab Werk. */
    public const PAGES = [
        'access' => [self::ADMINISTRATION, 'admin/zugriff'],
        'sitemap' => [self::ADMINISTRATION, 'sitemap'],
        'accounts' => [self::ADMINISTRATION, 'admin/konten'],
        'role_requests' => [self::ADMINISTRATION, 'admin/rollenantraege'],
        'service_accounts' => [self::ADMINISTRATION, 'admin/servicekonten'],
        'settings' => [self::ADMINISTRATION, 'admin/einstellungen'],
        'disclosure' => [self::ADMINISTRATION, 'admin/auskunft'],
        'archive' => [self::ADMINISTRATION, 'admin/archivangebote'],
        'trash' => [self::ADMINISTRATION, 'admin/papierkorb'],
        'system' => [self::SYSTEM, 'admin/system'],
        'backups' => [self::SYSTEM, 'admin/sicherungen'],
        'mail' => [self::SYSTEM, 'admin/mail'],
        'security_log' => [self::SYSTEM, 'admin/sicherheitsprotokoll'],
        'queue' => [self::SYSTEM, 'admin/warteschlange'],
        'retention' => [self::SYSTEM, 'admin/loeschfristen'],
        'environment' => [self::DEVELOPER, 'admin/umgebungsvariablen'],
        'schema' => [self::DEVELOPER, 'admin/datenbankschema'],
        'api' => [self::DEVELOPER, 'admin/api'],
        'runtime' => [self::DEVELOPER, 'admin/laufzeit'],
    ];

    /** Seiten, die Angaben zur ganzen Instanz zeigen (ADS15). */
    public const INSTANCE = ['system', 'environment', 'schema', 'settings', 'backups', 'mail', 'queue', 'runtime'];

    /**
     * Seiten der Etappen 2 bis 4 (#679 bis #681): Klasse mit Daten und Schritten. Jede hat ihr eigenes Recht, das keine andere Seite öffnet.
     *
     * @var array<string, class-string<Pages\PageContent>>
     */
    public const CONTENT = [
        'accounts' => Pages\AccountsPage::class,
        'role_requests' => Pages\RoleRequestsPage::class,
        'service_accounts' => Pages\ServiceAccountsPage::class,
        'settings' => Pages\SettingsPage::class,
        'disclosure' => Pages\DisclosurePage::class,
        'archive' => Pages\ArchivePage::class,
        'trash' => Pages\TrashPage::class,
        'backups' => Pages\BackupsPage::class,
        'mail' => Pages\MailPage::class,
        'security_log' => Pages\SecurityLogPage::class,
        'queue' => Pages\QueuePage::class,
        'retention' => Pages\RetentionPage::class,
        'runtime' => Pages\RuntimePage::class,
    ];

    /** Seiten, die immer eine frische Bestätigung mit dem zweiten Faktor verlangen (ADS7). */
    public const STEP_UP = ['environment'];

    /** @var (Closure(string, array<string, mixed>, Request): mixed)|null */
    private static ?Closure $renderer = null;

    /**
     * Antwort zu einer Ansicht des Moduls, z. B. mit Inertia. Null = Blade (`view()`).
     *
     * @param  (Closure(string, array<string, mixed>, Request): mixed)|null  $renderer
     */
    public static function renderUsing(?Closure $renderer): void
    {
        self::$renderer = $renderer;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @internal
     */
    public static function render(string $page, array $data, Request $request, string $setting = 'view'): mixed
    {
        $view = (string) self::setting($page, $setting);
        if (($page === 'environment' || isset(self::CONTENT[$page])) && is_callable(['Inertia\\Inertia', 'encryptHistory'])) {
            call_user_func(['Inertia\\Inertia', 'encryptHistory']);   // der Verlauf im Browser speichert die Daten nur verschlüsselt (ADS10)
        }
        $data = ['page' => ['key' => $page, 'label' => self::label($page), 'group' => self::PAGES[$page][0]], ...$data];

        return self::$renderer !== null ? (self::$renderer)($view, $data, $request) : response()->view($view, $data);
    }

    /** @return list<string> eingeschaltete Seiten in der Reihenfolge des Menüs */
    public static function enabled(): array
    {
        return array_values(array_filter(array_keys(self::PAGES), self::isEnabled(...)));
    }

    /** «Auskunft» bleibt aus, bis das Modul das Datum seiner nachgeführten Folgenabschätzung nennt (E4-5). */
    public static function isEnabled(string $page): bool
    {
        return isset(self::PAGES[$page]) && self::setting($page, 'enabled') === true && ($page !== 'disclosure' || PersonalData::assessed());
    }

    /** Recht, das die Seite öffnet. */
    public static function ability(string $page): string
    {
        return $page === 'security_log' ? AccessAdministration::AUDIT_READ : (string) self::setting($page, 'ability');
    }

    /**
     * Zweites Recht der Seite (`manage_ability`), z. B. zum Ändern der Verbindungen oder zum Wiederholen eines Auftrags; null, wenn sie keines kennt.
     *
     * @internal
     */
    public static function manageAbility(string $page): ?string
    {
        return match (true) {
            ! isset(self::CONTENT[$page]) || ! self::CONTENT[$page]::MANAGED => null,
            $page === 'trash' => (string) Trash::restoreAbility(),   // gilt auch ohne diese Seite (E4-8)
            default => (string) self::setting($page, 'manage_ability'),
        };
    }

    public static function label(string $page): string
    {
        return (string) __('eduksx::admin.pages.'.$page);
    }

    /** Adresse der Seite ohne Schrägstrich am Anfang. */
    public static function path(string $page): string
    {
        $path = self::setting($page, 'path');

        return trim(is_string($path) && $path !== '' ? $path : self::PAGES[$page][1], '/');
    }

    /**
     * Adresse der öffentlichen Fassung des Datenbankschemas (ADE4); null, wenn das Modul sie nicht veröffentlicht.
     *
     * @internal
     */
    public static function publicSchemaPath(): ?string
    {
        $path = self::setting('schema', 'public_path');

        return self::isEnabled('schema') && is_string($path) && trim($path, '/') !== '' ? trim($path, '/') : null;
    }

    /**
     * Zeigt das Modul die Beschreibung öffentlicher Operationen auch ohne Anmeldung (API D4)? Ab Werk ja, sobald die Seite an ist.
     *
     * @internal
     */
    public static function publicApi(): bool
    {
        return self::isEnabled('api') && self::setting('api', 'public') !== false;
    }

    /**
     * Darf «Ausprobieren» schreiben (ADS14)? In der Produktion nur, wenn das Modul es ausdrücklich erlaubt.
     *
     * @internal
     */
    public static function apiWrites(): bool
    {
        return ! Module::isProduction() || self::setting('api', 'write_in_production') === true;
    }

    /**
     * @return list<string> Schritte der Seite
     *
     * @internal
     */
    public static function steps(string $page): array
    {
        return isset(self::CONTENT[$page]) ? self::CONTENT[$page]::steps() : [];
    }

    public static function routeName(string $page): string
    {
        return 'eduksx.admin.'.$page;
    }

    /** @return list<string> */
    public static function middleware(): array
    {
        return array_values(array_map(strval(...), (array) config('eduksx.admin_pages.middleware', ['web', 'auth'])));
    }

    /**
     * Organisation, für die eine Seite Daten zeigt: die der laufenden Anfrage ({@see OrganizationContext}). Ohne sie geht es nur auf
     * einer Instanz mit genau einer Organisation weiter; sonst antwortet die Seite mit 403.
     *
     * @internal
     */
    public static function organization(): ?string
    {
        $organization = OrganizationContext::current();
        abort_if($organization === null && ! self::singleOrganization(), 403);

        return $organization;
    }

    /** @internal Hat das Modul festgehalten, dass die Instanz genau eine Organisation führt (ADS15)? */
    public static function singleOrganization(): bool
    {
        return config('eduksx.admin_pages.single_organization') === true;
    }

    /** Braucht der Aufruf eine frische Bestätigung mit dem zweiten Faktor? */
    public static function needsStepUp(string $page): bool
    {
        // nicht über die Punkt-Schreibweise: Namen von Rechten enthalten selbst einen Punkt
        $ability = ((array) config('eduksx.access.abilities', []))[self::ability($page)] ?? null;

        return in_array($page, self::STEP_UP, true) || (is_array($ability) && ($ability['step_up'] ?? false) === true);
    }

    /**
     * Soll ein Menüpunkt zu diesem Recht erscheinen? Nur für die Anzeige, ohne Eintrag im Protokoll ({@see AccessGates::shows()});
     * die Seite selbst prüft immer das Gate.
     */
    public static function shows(string $ability): bool
    {
        return config('eduksx.access.schema') !== null ? AccessGates::shows($ability) : Gate::allows($ability);
    }

    /**
     * Darf die Person das wirklich, mit der Prüfung des Gates? Für Angaben, die eine Seite nur mit einem weiteren Recht ausgibt.
     *
     * @internal
     */
    public static function allows(string $ability): bool
    {
        return self::shows($ability) && Gate::allows($ability);   // zuerst ohne Protokoll: Wer das Recht nicht hat, versucht hier nichts
    }

    /**
     * Was an der Konfiguration fehlt; leer, wenn alles stimmt oder keine Seite eingeschaltet ist.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $problems = [];
        $pages = (array) config('eduksx.admin_pages.pages', []);
        foreach ($pages as $page => $settings) {
            if (! isset(self::PAGES[$page])) {
                $problems[] = "Seite «{$page}» gibt es nicht.";
            } elseif (! is_array($settings)) {
                $problems[] = "Seite «{$page}»: Angaben als Liste erwartet.";
            }
        }
        $enabled = self::enabled();
        $manifest = (array) config('eduksx.access', []);
        $known = is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [];
        if (($restore = Trash::restoreAbility()) !== null) {   // auch ohne Seite: Die API prüft dasselbe Recht
            array_push($problems, ...(isset($known[$restore]) ? self::ownRightProblems($manifest, $restore, $enabled, 'trash', 'E4-8') : ["eduksx.trash.restore_ability: «{$restore}» fehlt im Manifest (eduksx.access.abilities)."]));
        }
        if ($enabled === []) {
            return $problems;
        }
        if (array_filter(self::middleware(), fn (string $m): bool => preg_match('/^auth(\.basic|[.:]|$)/', $m) === 1) === []) {
            $problems[] = 'eduksx.admin_pages.middleware prüft keine Anmeldung (z. B. [\'web\', \'auth\']).';
        }
        foreach ($enabled as $page) {
            $ability = self::ability($page);
            if ($page === 'security_log') {
                // Recht der Rechteverwaltung (`access.*`), nicht des Manifests: geprüft mit AccessAdmin (E3-5)
            } elseif ($ability === '' || ! isset($known[$ability])) {
                $problems[] = "Seite «{$page}»: Das Recht".($ability === '' ? '' : " «{$ability}»").' fehlt im Manifest (eduksx.access.abilities).';
            } elseif (in_array($page, self::INSTANCE, true) && ! self::reservedForOperator($manifest, $ability)) {
                $problems[] = "Seite «{$page}» zeigt Angaben zur ganzen Instanz: «{$ability}» muss im Kontext platform gelten, oder das Modul bestätigt mit eduksx.admin_pages.single_organization, dass die Instanz genau eine Organisation führt.";
            }
            if ($page === 'environment' && $ability !== '') {
                array_push($problems, ...self::ownRightProblems($manifest, $ability, $enabled, 'environment', 'ADS11'));
            }
            if (isset(self::CONTENT[$page]) && $ability !== '') {
                foreach ($enabled as $other) {
                    if ($other !== $page && self::ability($other) === $ability && ! (isset(self::CONTENT[$other]) && array_search($other, $enabled, true) < array_search($page, $enabled, true))) {
                        $problems[] = "Seite «{$page}» braucht ein eigenes Recht; «{$ability}» öffnet auch «{$other}».";
                    }
                }
                array_push($problems, ...self::CONTENT[$page]::problems($ability), ...self::manageProblems($manifest, $known, $page, $enabled));
            }
            if ((string) self::setting($page, 'view') === '') {
                $problems[] = "Seite «{$page}»: Die Ansicht (view) fehlt.";
            }
        }
        if (in_array('schema', $enabled, true)) {
            array_push($problems, ...DatabaseSchema::problems());
        }
        if (in_array('api', $enabled, true)) {
            if ((string) self::setting('api', 'swagger_view') === '') {
                $problems[] = 'Seite «api»: Die Ansicht für Swagger UI (swagger_view) fehlt; beide Darstellungen gehören dazu (ADE5).';
            }
            if (! is_file((string) self::setting('api', 'spec'))) {
                $problems[] = 'Seite «api»: Die OpenAPI-Datei (spec) fehlt.';
            }
        }
        $paths = [...array_map(self::path(...), $enabled), ...(self::publicSchemaPath() !== null ? [self::publicSchemaPath()] : [])];
        if (count($paths) !== count(array_unique($paths))) {
            $problems[] = 'Zwei Seiten haben dieselbe Adresse.';
        }

        return $problems;
    }

    /**
     * Das zweite Recht einer Seite steht ebenfalls im Manifest und öffnet keine Seite.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $known
     * @param  list<string>  $enabled
     * @return list<string>
     */
    private static function manageProblems(array $manifest, array $known, string $page, array $enabled): array
    {
        $manage = self::manageAbility($page);

        return match (true) {
            $manage === null => [],
            $manage === '' || ! isset($known[$manage]) => ["Seite «{$page}»: Das Recht für die Schritte (".($page === 'trash' ? 'eduksx.trash.restore_ability' : 'manage_ability').') fehlt im Manifest (eduksx.access.abilities).'],
            in_array($manage, array_map(self::ability(...), $enabled), true) => ["Seite «{$page}»: «{$manage}» (manage_ability) braucht ein eigenes Recht, das keine Seite öffnet."],
            in_array($manage, array_map(self::manageAbility(...), array_diff($enabled, [$page])), true) => ["Seite «{$page}»: «{$manage}» (manage_ability) gilt auch für eine andere Seite; jede braucht ein eigenes Recht."],
            in_array($page, self::INSTANCE, true) && ! self::reservedForOperator($manifest, $manage) => ["Seite «{$page}»: «{$manage}» (manage_ability) muss im Kontext platform gelten, wie das Recht der Seite."],
            default => [],
        };
    }

    /**
     * «Umgebungsvariablen» hat ein eigenes Recht, das keine Rolle von selbst erhält (ADS11): Sonst schaltete ein Update die Seite in
     * der Produktion still frei. Das Recht steht darum allein in seiner Modulrolle, die keine Vorlage vergibt. Dasselbe gilt für das
     * Wiederherstellen im Papierkorb (E4-8).
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<string>  $enabled
     * @return list<string>
     */
    private static function ownRightProblems(array $manifest, string $ability, array $enabled, string $for, string $rule): array
    {
        $problems = [];
        foreach ($enabled as $page) {
            if ($page !== $for && self::ability($page) === $ability) {
                $problems[] = "Seite «{$for}» braucht ein eigenes Recht; «{$ability}» öffnet auch «{$page}» ({$rule}).";
            }
        }
        $roles = [];
        foreach (is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [] as $role => $abilities) {
            if (in_array($ability, (array) $abilities, true)) {
                $roles[] = (string) $role;
                if ((array) $abilities !== [$ability]) {
                    $problems[] = "Seite «{$for}»: Das Recht «{$ability}» steht allein in einer eigenen Rolle, nicht zusammen mit anderen in «{$role}» ({$rule}).";
                }
            }
        }
        if (($manifest['schema'] ?? null) === null) {
            if (($manifest['abilities'][$ability]['sensitive'] ?? false) !== true) {
                $problems[] = "Seite «{$for}»: «{$ability}» braucht sensitive => true, sonst hat es jeder Super-Admin von selbst ({$rule}).";
            }
            foreach (is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [] as $role => $abilities) {
                if (array_intersect($roles, (array) $abilities) !== []) {
                    $problems[] = "Seite «{$for}»: Die Rolle «{$role}» schliesst das Recht «{$ability}» über eine andere Rolle ein ({$rule}).";
                }
            }
        }
        foreach (is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [] as $function => $given) {
            if (array_intersect($roles, (array) $given) !== []) {
                $problems[] = "Seite «{$for}»: Die Vorlage gibt das Recht «{$ability}» der Funktionsrolle «{$function}»; vergeben wird es nur einzeln ({$rule}).";
            }
        }

        return $problems;
    }

    /** @throws LogicException */
    public static function assertConfigured(): void
    {
        $problems = self::problems();
        if ($problems !== []) {
            throw new LogicException('eduksx.admin_pages: '.implode(' | ', $problems));
        }
    }

    /** @param  array<array-key, mixed>  $manifest */
    private static function reservedForOperator(array $manifest, string $ability): bool
    {
        return self::singleOrganization()
            || (($manifest['schema'] ?? null) !== null && AccessManifest::context($manifest, $ability) === 'platform');
    }

    private static function setting(string $page, string $name): mixed
    {
        return config("eduksx.admin_pages.pages.{$page}.{$name}");
    }
}
