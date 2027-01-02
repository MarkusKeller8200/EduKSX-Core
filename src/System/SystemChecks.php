<?php

namespace EduKSX\Core\System;

use Closure;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Archive\ArchiveOffers;
use EduKSX\Core\Auth\SignInEnvironment;
use EduKSX\Core\Auth\SignInNotices;
use EduKSX\Core\Backup\BackupHealth;
use EduKSX\Core\Disclosure\PersonalData;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Events\EventOutbox;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Federation\EmergencyAccess;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailRedirect;
use EduKSX\Core\Pdf\PdfText;
use EduKSX\Core\Platform\Health;
use EduKSX\Core\Platform\ModuleList;
use EduKSX\Core\Retention\RetentionRun;
use EduKSX\Core\Security\Alerts;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ServiceResponsibles;
use EduKSX\Core\Trash\Trash;
use EduKSX\Core\Trash\TrashKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Prüfungen der Konfiguration für die Systemseite der Administration (#93, aus dem Glossary `ConfigCheck`): fehlende,
 * unsichere oder widersprüchliche Einstellungen als Liste von {@see SystemCheck}. Gibt nie Werte von Geheimnissen aus.
 *
 * Eingebaute Prüfungen (Auswahl in `eduksx.system.checks`): app_key, debug, url, secure_cookies, database, storage,
 * mail, queue, health (die Prüfungen von `/health` als eigener Bereich), backup (Datensicherung, #277), erasure
 * (Löschregister, #276), ident_reconciliation (Bestandsabgleich mit Ident, #310), emergency_accounts (Notfallkonten, #352),
 * service_accounts (Servicekonten ohne verantwortliche Person, #398), modules (ungültige Einträge der Modulliste, #522),
 * browser_permissions (Seiten mit Mikrofon oder Standort, #531, #562),
 * commands (Funktionsadresse für heikle Befehle, #555), content_policy (Inhaltsregeln des Browsers, #530, #659), rest_register (Ruheregister, #559),
 * outbox (ausgehende Ereignisse, #591), trash (Papierkorb, #657), admin_pages (gesperrte Auskunft, unlesbare Archivangebote, #681),
 * pdf (PDF lesen, #650).
 * Eigene Prüfungen im Modul:
 *
 *     SystemChecks::register('suchindex', fn () => [SystemCheck::ok('Daten', 'Suchindex', 'zuletzt 18.12.2026 03:00')]);
 *
 * Wirft eine Prüfung, erscheint sie als Fehler mit festem Text; Einzelheiten nur im Protokoll (Klasse, nie Meldung).
 * Ein unbekannter Name in `eduksx.system.checks` erscheint ebenso als Fehler. Hinweise eigener Prüfungen sind feste
 * Texte für Administrator:innen: nie Personendaten, Geheimnisse oder Ausnahmetexte.
 *
 * @experimental
 */
final class SystemChecks
{
    public const BUILT_IN = ['app_key', 'debug', 'url', 'secure_cookies', 'database', 'storage', 'mail', 'queue', 'health', 'backup', 'erasure', 'rest_register', 'platform_audit', 'emergency_accounts', 'service_accounts', 'commands', 'modules', 'browser_permissions', 'content_policy', 'trash', 'alerts', 'outbox', 'admin_pages', 'pdf'];

    /** @var array<string, Closure(): (SystemCheck|list<SystemCheck>)> */
    private static array $custom = [];

    /** @param  Closure(): (SystemCheck|list<SystemCheck>)  $check */
    public static function register(string $name, Closure $check): void
    {
        if (in_array($name, self::BUILT_IN, true)) {
            throw new InvalidArgumentException("«{$name}» ist eine eingebaute Prüfung; bitte einen eigenen Namen wählen.");
        }
        self::$custom[$name] = $check;
    }

    public static function forget(): void
    {
        self::$custom = [];
    }

    /** @return list<SystemCheck> */
    public static function run(): array
    {
        $out = [];
        foreach ((array) config('eduksx.system.checks', self::BUILT_IN) as $name) {
            $name = (string) $name;
            array_push($out, ...self::guarded($name, fn () => self::builtIn($name)));
        }
        foreach (self::$custom as $name => $check) {
            array_push($out, ...self::guarded($name, function () use ($check) {
                $result = $check();

                return $result instanceof SystemCheck ? [$result] : $result;
            }));
        }

        return $out;
    }

    /** @param  list<SystemCheck>  $checks */
    public static function hasErrors(array $checks): bool
    {
        return array_filter($checks, fn (SystemCheck $c): bool => $c->status === SystemCheck::ERROR) !== [];
    }

    /**
     * @param  Closure(): list<SystemCheck>  $run
     * @return list<SystemCheck>
     */
    private static function guarded(string $name, Closure $run): array
    {
        try {
            return $run();
        } catch (Throwable $e) {
            Log::warning('eduksx.system.check_failed', ['check' => $name, 'exception' => $e::class]);

            return [SystemCheck::error('Prüfungen', $name, 'Prüfung fehlgeschlagen; Einzelheiten im Protokoll.')];
        }
    }

    /** @return list<SystemCheck> Papierkorb: löscht der Löschlauf nach der Frist? */
    private static function trash(): array
    {
        if (Trash::kinds() === []) {
            return [];
        }
        $days = Trash::days();
        $paused = array_filter(Trash::kinds(), fn (TrashKind $kind): bool => in_array('trash_'.$kind->key(), (array) config('eduksx.retention.paused', []), true));

        return [match (true) {
            ! Trash::validDays() => SystemCheck::warning('Daten', 'Papierkorb', "EDUKSX_TRASH_DAYS braucht eine ganze Zahl ab 1. Bis dahin gelten {$days} Tage."),
            ! RetentionRun::enabled() => SystemCheck::warning('Daten', 'Papierkorb', 'Nach der Frist wird nichts gelöscht: eduksx.retention.enabled einschalten.'),
            Trash::restoreAbility() === null => SystemCheck::warning('Daten', 'Papierkorb', 'Niemand kann etwas wiederherstellen: eduksx.trash.restore_ability fehlt.'),
            $paused !== [] => SystemCheck::warning('Daten', 'Papierkorb', count($paused).' Arten sind im Löschlauf angehalten und bleiben nach der Frist liegen.'),
            default => SystemCheck::ok('Daten', 'Papierkorb', "Endgültig gelöscht nach {$days} Tagen."),
        }];
    }

    /** @return list<SystemCheck> was eine eingeschaltete Administrationsseite still verbirgt (#681) */
    private static function adminPages(): array
    {
        $checks = [];
        if (config('eduksx.admin_pages.pages.disclosure.enabled') === true && ! PersonalData::assessed()) {
            $checks[] = SystemCheck::warning('Daten', 'Auskunft', 'Die Seite ist gesperrt: eduksx.disclosure.assessed_on nennt kein gültiges Datum der nachgeführten Folgenabschätzung.');
        }
        if (config('eduksx.admin_pages.pages.archive.enabled') === true && ($hidden = ArchiveOffers::unreadableKinds()) !== []) {
            $checks[] = SystemCheck::warning('Daten', 'Archivangebote', 'Offene Angebote sieht niemand, weil ArchiveOffers::readUsing() fehlt für: '.implode(', ', $hidden).'.');
        }

        return $checks;
    }

    /** @return list<SystemCheck> ausgehende Ereignisse: nur Anzahlen */
    private static function outbox(): array
    {
        if (! EventOutbox::enabled()) {
            return [];
        }
        if (! EventOutbox::installed()) {
            return [SystemCheck::error('Plattform', 'Ausgehende Ereignisse', 'Tabelle event_outbox fehlt: vendor:publish --tag=eduksx-outbox-migrations und migrieren.')];
        }
        $status = EventOutbox::status();

        return [match (true) {
            $status['failed'] > 0 => SystemCheck::warning('Plattform', 'Ausgehende Ereignisse', $status['failed'].' aufgegeben: Einrichtung prüfen, danach eduksx:ereignisse-senden --erneut.'),
            $status['oldest_minutes'] > 60 => SystemCheck::warning('Plattform', 'Ausgehende Ereignisse', $status['waiting'].' warten seit mehr als einer Stunde: Empfänger nicht erreichbar oder Zeitplan läuft nicht.'),
            default => SystemCheck::ok('Plattform', 'Ausgehende Ereignisse', $status['waiting'].' warten.'),
        }];
    }

    /** @return list<SystemCheck> */
    private static function builtIn(string $name): array
    {
        $production = SystemOverview::stage() === 'prod';

        return match ($name) {
            'app_key' => [(string) config('app.key') !== ''
                ? SystemCheck::ok('Anwendung', 'Schlüssel (APP_KEY)')
                : SystemCheck::error('Anwendung', 'Schlüssel (APP_KEY)', 'APP_KEY bzw. APP_KEY_FILE setzen.')],
            'debug' => [$production && (bool) config('app.debug')
                ? SystemCheck::error('Anwendung', 'Fehleranzeige (APP_DEBUG)', 'Im Betrieb APP_DEBUG=false setzen – sonst sieht man Details zu Fehlern.')
                : SystemCheck::ok('Anwendung', 'Fehleranzeige (APP_DEBUG)')],
            'url' => [self::url($production)],
            'secure_cookies' => [$production && ! (bool) config('session.secure')
                ? SystemCheck::error('Anwendung', 'Sichere Cookies (SESSION_SECURE_COOKIE)', 'Im Betrieb SESSION_SECURE_COOKIE=true setzen.')
                : SystemCheck::ok('Anwendung', 'Sichere Cookies (SESSION_SECURE_COOKIE)')],
            'database' => [self::database()],
            'storage' => [is_writable(storage_path())
                ? SystemCheck::ok('Daten', 'Speicher beschreibbar (storage/)')
                : SystemCheck::error('Daten', 'Speicher beschreibbar (storage/)', 'Rechte des Volumens prüfen.')],
            'mail' => [MailConnections::configured()
                ? SystemCheck::ok('Mail', 'Versand eingerichtet', MailConnections::locked() ? 'über die Umgebung' : 'über die Administration')
                : SystemCheck::warning('Mail', 'Versand eingerichtet', ! MailConnections::locked() && MailConnections::default()?->signInRequired() === true
                    ? 'Das Versandkonto muss sich in der Administration neu bei Microsoft anmelden. Bis dahin gehen keine Mails hinaus.' : 'Kein geprüfter Versand: Verbindung in der Administration testen oder MAIL_MAILER und MAIL_FROM_ADDRESS setzen.'),
                new SystemCheck('Mail', 'Umleitung auf dev und test', ...MailRedirect::health())],
            'queue' => [$production && config('queue.default') === 'sync'
                ? SystemCheck::warning('Betrieb', 'Warteschlange (QUEUE_CONNECTION)', 'Mit «sync» gibt es keine Wiederholung bei Fehlern; «database» mit einem Worker verwenden.')
                : SystemCheck::ok('Betrieb', 'Warteschlange (QUEUE_CONNECTION)', (string) config('queue.default'))],
            'health' => self::health(),
            'erasure' => array_map(fn (array $row): SystemCheck => new SystemCheck('Löschregister', $row['name'], $row['status'], $row['hint'], $row['public'] ?? null), ErasureRegister::health()),
            'rest_register' => array_map(fn (array $row): SystemCheck => new SystemCheck('Ruheregister', 'Aufbewahrung', $row[0], $row[1]), RestRegister::health()),
            'backup' => array_map(fn (array $row): SystemCheck => new SystemCheck('Sicherung', $row['name'], $row['status'], $row['hint']), BackupHealth::checks()),
            'platform_audit' => self::platformAudit(),
            'ident_reconciliation' => array_map(fn (array $row): SystemCheck => new SystemCheck('Anmeldung', 'Bestandsabgleich mit Ident', $row[0], $row[1], $row[2] ?? null), IdentReconciliation::health()),
            'emergency_accounts' => array_map(fn (array $row): SystemCheck => new SystemCheck('Anmeldung', 'Notfallkonten', $row[0], $row[1]), EmergencyAccess::health()),
            'commands' => ! AccessState::enabled() ? [] : array_map(
                fn (string $problem): SystemCheck => SystemCheck::warning('Betrieb', 'Heikle Befehle', $problem.' Schritte mit zwei Personen gehen so ausserhalb von Test nicht.'),
                array_values(array_unique(array_filter([CommandProof::undelivered(), CommandProof::undelivered('breakglass')])))),
            'alerts' => self::alerts(),
            'service_accounts' => ($count = ServiceResponsibles::withoutPerson()) === 0 ? []
                : [SystemCheck::warning('Servicekonten', 'Verantwortliche Person', $count.' ohne verantwortliche Person: neue Person vorschlagen oder das Servicekonto ausschalten.')],
            'modules' => array_map(fn (string $problem): SystemCheck => SystemCheck::warning('Anwendung', 'Modulliste', $problem, 'Ein Eintrag ist ungültig oder doppelt und fehlt darum im Umschalter: EDUKSX_MODULES bzw. eduksx.modules prüfen.'), ModuleList::problems()),
            'browser_permissions' => self::browserPermissions(),
            'content_policy' => self::contentPolicy(),
            'trash' => self::trash(),
            'admin_pages' => self::adminPages(),
            'outbox' => self::outbox(),
            'pdf' => config('eduksx.pdf.enabled') !== true ? [] : [PdfText::available() ? SystemCheck::ok('Dateien', 'PDF lesen', 'pdftotext ist installiert')
                : SystemCheck::warning('Dateien', 'PDF lesen', 'Das Programm pdftotext fehlt (Paket poppler-utils) oder lässt sich nicht starten: Text aus PDF lässt sich nicht lesen.')],
            default => throw new InvalidArgumentException("Keine eingebaute Prüfung «{$name}»."),
        };
    }

    /**
     * Protokoll der Plattform (Architektur RO16, #343): Schalter, Empfänger der Meldung, Frist der Zuweisungen.
     *
     * @return list<SystemCheck>
     */
    private static function platformAudit(): array
    {
        if (! PlatformAudit::available()) {
            return [];
        }
        $rows = PlatformAudit::health();

        return $rows === []
            ? [SystemCheck::ok('Protokoll der Plattform', 'Lesen nach RO16', 'ausgeschaltet bis zur Klärung (PP12)')]
            : array_map(fn (array $row): SystemCheck => new SystemCheck('Protokoll der Plattform', 'Lesen nach RO16', $row[0], $row[1], $row[2] ?? null), $rows);
    }

    /**
     * Meldung auffälliger Zugriffe (#298, #385): Empfänger, Kontomodell und Tabelle.
     *
     * @return list<SystemCheck>
     */
    private static function alerts(): array
    {
        if (! Alerts::enabled()) {
            return [];
        }
        $missing = array_keys(array_filter([
            'EDUKSX_ALERT_CONTACTS fehlt: Der Betrieb erhält keine Meldung, es bleibt beim Eintrag im Sicherheitsprotokoll.' => Alerts::operatorContacts() === [],
            'Das Modul nennt keine Funktionsadresse der Schule (Alerts::schoolUsing()): Es bleibt beim Eintrag im Protokoll der Schule.' => ! Alerts::schoolConfigured(),
            'Das Modul nennt keine Mailadresse der Konten (SignInNotices::addressUsing()): Personen erhalten keine Mail.' => ! SignInNotices::configured(),
            'Tabelle auth_sign_in_marks fehlt: vendor:publish --tag=eduksx-sign-in-environment-migrations und migrieren.' => SignInEnvironment::enabled() && ! SignInEnvironment::installed(),
            'Das Sicherheitsprotokoll fehlt: Meldungen werden nicht festgehalten. Bitte die Migrationen ausführen.' => ! SecurityLog::installed(),
        ]));

        return $missing === [] ? [SystemCheck::ok('Sicherheit', 'Auffällige Zugriffe melden', 'eingeschaltet')]
            : array_map(fn (string $hint): SystemCheck => SystemCheck::warning('Sicherheit', 'Auffällige Zugriffe melden', $hint), $missing);
    }

    /**
     * Seiten, auf denen der Browser nach Mikrofon oder Standort fragen darf (#531, #562).
     *
     * @return list<SystemCheck>
     */
    private static function browserPermissions(): array
    {
        $out = [];
        foreach (BrowserPermissions::OPENABLE as $feature => [, $label]) {
            $pages = BrowserPermissions::pages($feature);
            $out[] = SystemCheck::ok('Browser', $label, $pages === [] ? 'auf allen Seiten gesperrt' : 'erlaubt auf: '.implode(', ', $pages));
            $invalid = BrowserPermissions::invalid($feature);
            if ($invalid !== []) {
                $out[] = SystemCheck::warning('Browser', $label, 'Ungültig und darum gesperrt: '.implode(', ', $invalid).'. Einzelne Seiten nennen, z. B. /diktat.', 'Ungültige Angabe und darum gesperrt. Einzelne Seiten nennen, z. B. /diktat.');
            }
        }

        return $out;
    }

    /**
     * Inhaltsregeln des Browsers (#530, #659): Stand beider Schalter, zusätzliche Quellen, einbettbare Seiten, ungültige Angaben.
     *
     * @return list<SystemCheck>
     */
    private static function contentPolicy(): array
    {
        $out = [];
        foreach (['content_policy' => ['Inhaltsregeln', 'Fremde Inhalte'], 'trusted_types' => ['Trusted Types', 'Unsichere Stellen im Code']] as $switch => [$label, $what]) {
            $variable = ContentPolicy::SWITCHES[$switch];
            $out[] = match (true) {
                ! ContentPolicy::validMode($switch) => SystemCheck::warning('Browser', $label, "{$variable} kennt nur off, report und enforce. Bis dahin meldet der Browser Verstösse nur."),
                ContentPolicy::mode($switch) === ContentPolicy::OFF => SystemCheck::warning('Browser', $label, "{$what} werden weder gemeldet noch blockiert. {$variable}=report setzen."),
                ContentPolicy::mode($switch) === ContentPolicy::REPORT => SystemCheck::ok('Browser', $label, "{$what} werden nur in der Konsole des Browsers gemeldet. Bleibt sie leer, mit {$variable}=enforce blockieren."),
                default => SystemCheck::ok('Browser', $label, "{$what} werden blockiert."),
            };
        }
        $more = [];
        foreach (ContentPolicy::settings() as $setting) {
            $sources = array_diff(ContentPolicy::sources($setting), $setting === 'frame_src' ? ["'self'"] : []);
            if ($sources !== []) {
                $more[] = $setting.': '.implode(', ', $sources);
            }
        }
        if ($more !== []) {
            $out[] = SystemCheck::ok('Browser', 'Zusätzlich erlaubt', implode('; ', $more));
        }
        $pages = ContentPolicy::embeddable();
        if ($pages !== []) {
            $out[] = SystemCheck::ok('Browser', 'Einbetten', 'Andere Websites dürfen einbetten: '.implode('; ', array_map(fn (string $page, array $sites): string => $page.' ('.implode(', ', $sites).')', array_keys($pages), $pages)));
        }
        if (config('eduksx.security_headers.script_policy') !== null) {
            $out[] = SystemCheck::warning('Browser', 'Inhaltsregeln', ContentPolicy::keepsScriptRule()
                ? 'EDUKSX_SCRIPT_POLICY heisst jetzt EDUKSX_CONTENT_POLICY. Bis dort «enforce» steht, blockiert der Browser weiterhin nur fremde Skripte.'
                : 'EDUKSX_SCRIPT_POLICY wirkt nicht mehr. Der Schalter heisst jetzt EDUKSX_CONTENT_POLICY.');
        }
        $invalid = ContentPolicy::invalid();
        if ($invalid !== []) {
            $out[] = SystemCheck::warning('Browser', 'Inhaltsregeln', 'Ungültig und darum nicht erlaubt: '.implode(', ', $invalid).'. https-Adresse ohne «*» angeben.', 'Eine Angabe ist ungültig und darum nicht erlaubt. https-Adresse ohne «*» angeben.');
        }

        return $out;
    }

    private static function url(bool $production): SystemCheck
    {
        $url = (string) config('app.url');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        if ($production && ! str_starts_with($url, 'https://')) {
            return SystemCheck::error('Anwendung', 'Adresse (APP_URL)', 'Im Betrieb mit https:// – sonst stimmen Links und sichere Cookies nicht.');
        }
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1'], true)) {
            return $production
                ? SystemCheck::error('Anwendung', 'Adresse (APP_URL)', 'APP_URL auf die öffentliche Adresse setzen.')
                : SystemCheck::ok('Anwendung', 'Adresse (APP_URL)', 'lokal');
        }

        return SystemCheck::ok('Anwendung', 'Adresse (APP_URL)', $host);
    }

    private static function database(): SystemCheck
    {
        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            Log::warning('eduksx.system.database_unreachable', ['exception' => $e::class]);

            return SystemCheck::error('Daten', 'Datenbank erreichbar', 'Verbindung bzw. Datei prüfen; Einzelheiten im Protokoll.');
        }
        $detail = DB::getDriverName();
        if ($detail === 'pgsql') {
            $row = (array) DB::selectOne("select current_setting('server_version') as v, current_schema() as s");
            $detail = 'PostgreSQL '.$row['v'].', Schema '.$row['s'];
        }

        return SystemCheck::ok('Daten', 'Datenbank erreichbar', $detail);
    }

    /**
     * Die Prüfungen von `/health` mit ihren festen Meldungen; ok → ok, degraded → Warnung, fail → Fehler.
     *
     * @return list<SystemCheck>
     */
    private static function health(): array
    {
        $out = [];
        foreach (Health::report()['checks'] as $name => $check) {
            $status = match ($check['status'] ?? 'fail') {
                'ok' => SystemCheck::OK,
                'degraded' => SystemCheck::WARNING,
                default => SystemCheck::ERROR,
            };
            $out[] = new SystemCheck('Bereitschaft (/health)', (string) $name, $status, (string) ($check['message'] ?? ''));
        }

        return $out;
    }
}
