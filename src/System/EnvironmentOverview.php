<?php

namespace EduKSX\Core\System;

/**
 * Werte aus der Umgebung (`.env` bzw. compose) zum Ansehen auf der Systemseite (#93, aus dem Glossary). Nur lesen:
 * Die Anwendung schreibt die Umgebung des Servers nie. Geheimnisse erscheinen nur als «gesetzt / nicht gesetzt»; als
 * geheim gilt, was das Modul so kennzeichnet, und immer jeder Name mit KEY, SECRET, PASS, PWD, TOKEN, DSN, CREDENTIAL,
 * PRIVATE, AUTH, SALT, COOKIE, WEBHOOK, HMAC, SIGNING, SIGNATURE oder LOGIN, jeder Benutzername und jeder Code (#604). In Adressen sind Zugangsdaten, Werte der Abfrage und Anker verborgen; eine Adresse,
 * die sich nicht eindeutig lesen lässt, gilt ganz als geheim (#608). Mit `NAME_FILE` erscheint nur, dass der Wert aus
 * einer Datei kommt, nie Pfad oder Inhalt.
 *
 * Core bringt die gemeinsamen Werte mit ({@see DEFAULT_ITEMS}); das Modul ergänzt eigene über `eduksx.system.environment`
 * (Liste von `[Name, Gruppe, geheim, Bedeutung]`; ein fünfter Wert {@see FUNCTION_ADDRESS} oder {@see PERSON} sagt, was eine
 * Mailadresse darin ist).
 *
 * Für die gemeinsame Seite «Umgebungsvariablen» gilt {@see page()} mit der strengeren Positivliste.
 *
 * @experimental
 */
final class EnvironmentOverview
{
    /** Bestätigte Funktionsadresse, z. B. des Sekretariats: Die Mailadresse bleibt sichtbar. */
    public const FUNCTION_ADDRESS = 'function_address';

    /** Angabe zu einer Person: bleibt ganz verborgen. */
    public const PERSON = 'person';

    /** @var list<array{0: string, 1: string, 2: bool, 3: string}> Name, Gruppe, geheim, Bedeutung */
    public const DEFAULT_ITEMS = [
        ['APP_NAME', 'Anwendung', false, 'Name der Anwendung (Titel, Absendername)'],
        ['APP_ENV', 'Anwendung', false, 'Umgebung (production, test, local)'],
        ['APP_DEBUG', 'Anwendung', false, 'Fehlerdetails anzeigen – im Betrieb immer false'],
        ['APP_URL', 'Anwendung', false, 'öffentliche Adresse der Instanz'],
        ['APP_KEY', 'Anwendung', true, 'Schlüssel für Verschlüsselung und Sitzungen'],
        ['EDUKSX_MODULE', 'Anwendung', false, 'Schlüssel des Moduls im Register'],
        ['EDUKSX_VERSION', 'Anwendung', false, 'Version des Moduls (sonst Datei VERSION)'],
        ['APP_STUFE', 'Anwendung', false, 'Stufe in der Anzeige: dev, beta, rc oder stabil (leer = dev)'],
        ['APP_VERSION', 'Anwendung', false, 'künftige Version aus dem Build, nur auf dev angezeigt'],
        ['APP_COMMIT', 'Anwendung', false, 'Commit des Builds'],
        ['DB_CONNECTION', 'Datenbank', false, 'sqlite oder pgsql'],
        ['DB_HOST', 'Datenbank', false, 'Server von PostgreSQL'],
        ['DB_PORT', 'Datenbank', false, 'Port von PostgreSQL'],
        ['DB_DATABASE', 'Datenbank', false, 'Datei (SQLite) bzw. Name (PostgreSQL)'],
        ['DB_USERNAME', 'Datenbank', true, 'Zugang zu PostgreSQL'],
        ['DB_PASSWORD', 'Datenbank', true, 'Passwort des Zugangs'],
        ['MAIL_MAILER', 'Mail', false, 'gesetzt = Versand nur über die Umgebung'],
        ['MAIL_HOST', 'Mail', false, 'SMTP-Server'],
        ['MAIL_PORT', 'Mail', false, 'Port des SMTP-Servers'],
        ['MAIL_PASSWORD', 'Mail', true, 'Passwort des SMTP-Zugangs'],
        ['QUEUE_CONNECTION', 'Betrieb', false, 'Warteschlange'],
        ['CACHE_STORE', 'Betrieb', false, 'Zwischenspeicher'],
        ['SESSION_DRIVER', 'Betrieb', false, 'Sitzungen'],
        ['SESSION_LIFETIME', 'Betrieb', false, 'Dauer der Sitzung ohne Aktivität, in Minuten'],
        ['FILESYSTEM_DISK', 'Betrieb', false, 'Ablage für Dateien'],
        ['LOG_CHANNEL', 'Betrieb', false, 'Ziel der Protokolle'],
        ['LOG_LEVEL', 'Betrieb', false, 'Stufe der Protokolle'],
        ['EDUKSX_EVENTS_KEYS', 'Plattform', true, 'Schlüssel für Ereignisse (S4)'],
        ['EDUKSX_EVENTS_SOURCES', 'Plattform', false, 'erlaubte Absender der Ereignisse'],
        ['EDUKSX_IDENT_URL', 'Plattform', false, 'Adresse von EduKSX-Ident'],
        ['EDUKSX_IDENT_TOKEN', 'Plattform', true, 'Dienst-Token des Moduls bei Ident'],
        ['EDUKSX_IDENT_HANDOVER_TOKEN', 'Plattform', true, 'Dienst-Token nur für die Übergabe lokaler Rollen an Ident'],
        ['EDUKSX_ACCESS_HANDOVER_ORGANIZATIONS', 'Plattform', false, 'Schulen, die lokale Rollen an Ident übergeben'],
    ];

    private const SECRET_PATTERN = '/(KEY|SECRET|PASS|PWD|_PW$|TOKEN|DSN|CREDENTIAL|PRIVATE|AUTH|SALT|COOKIE|WEBHOOK|HMAC|SIGNING|SIGNATURE|LOGIN|USERNAME|_USER$|_CODE$)/i';

    /** Weitere gesetzte Variablen erscheinen nur mit diesen Anfängen, nie PATH, HOSTNAME oder andere des Systems. */
    private const PREFIXES = '/^(APP|AUTH|AWS|BROADCAST|CACHE|DB|EDUKSX|FILESYSTEM|LOG|MAIL|MEMCACHED|POSTMARK|QUEUE|REDIS|RESEND|SES|SESSION|SLACK|TURNSTILE|VITE)_/';

    private const EMAIL = '/[^\s@,;:<>"()]+@[^\s@,;:<>"()]+/';

    /**
     * @return list<array{name: string, group: string, secret: bool, meaning: string, set: bool, from_file: bool, value: string|null}>
     */
    public static function items(): array
    {
        /** @var list<array{0: string, 1: string, 2: bool, 3: string}> $extra */
        $extra = (array) config('eduksx.system.environment', []);
        $out = [];
        $seen = [];
        foreach ([...self::DEFAULT_ITEMS, ...$extra] as [$name, $group, $secret, $meaning]) {
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $secret = $secret || self::isSecret($name);
            $value = getenv($name);
            $fromFile = ($value === false || $value === '') && getenv($name.'_FILE') !== false;
            $set = $fromFile || ($value !== false && $value !== '');
            $shown = null;
            if ($set && ! $secret && ! $fromFile) {
                // zuerst verbergen, dann kürzen: Ein abgeschnittenes «@» würde Zugangsdaten sichtbar machen
                $shown = self::withoutCredentials((string) $value);
                $secret = $shown === null;
            }
            $out[] = [
                'name' => $name,
                'group' => $group,
                'secret' => $secret,
                'meaning' => $meaning,
                'set' => $set,
                'from_file' => $fromFile,
                'value' => $shown === null ? null : mb_substr($shown, 0, 200),
            ];
        }

        return $out;
    }

    /**
     * Wert ohne Zugangsdaten. Eine Liste mit Komma prüft jedes Stück einzeln; `null`, wenn ein Stück Zugangsdaten
     * enthalten könnte und sich nicht eindeutig lesen lässt.
     */
    private static function withoutCredentials(string $value): ?string
    {
        if (! str_contains($value, '://')) {
            // «benutzer:passwort@server» ohne Schema; eine gewöhnliche Mailadresse hat keinen Doppelpunkt davor
            return preg_match('/:.*@/s', $value) === 1 ? null : $value;
        }
        $parts = [];
        foreach (explode(',', $value) as $part) {
            $address = self::maskedAddress(trim($part));
            if ($address === null) {
                return null;
            }
            $parts[] = $address;
        }

        return implode(',', $parts);
    }

    private static function maskedAddress(string $address): ?string
    {
        // Schema, Zugangsdaten, Server mit Port, Pfad, Abfrage, Anker. Ein «@» ausserhalb der Zugangsdaten deutet auf ein
        // Passwort mit Sonderzeichen hin, dann passt der Ausdruck nicht.
        $pattern = '~^([a-z][a-z0-9+.\-]*://)([^/?#@\s]*@)?((?:\[[0-9a-f:.]+\]|[^/?#@:\s\[\]]*)(?::\d+)?)(/[^?#@\s]*)?(\?[^#@\s]*)?(#[^@\s]*)?$~iD';
        if (preg_match($pattern, $address, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $query = isset($m[5]) ? '?'.implode('&', array_map(
            fn (string $pair): string => str_contains($pair, '=') ? explode('=', $pair, 2)[0].'=***' : '***',
            explode('&', substr($m[5], 1)),
        )) : '';

        return $m[1].(isset($m[2]) ? '***@' : '').$m[3].($m[4] ?? '').$query.(isset($m[6]) ? '#***' : '');
    }

    /** Gilt der Name immer als geheim, was immer Core oder Modul dazu angeben? */
    public static function isSecret(string $name): bool
    {
        return preg_match(self::SECRET_PATTERN, $name) === 1;
    }

    /**
     * Daten der gemeinsamen Seite «Umgebungsvariablen» (#604, KONZEPT-ADMINSEITEN D1, ADS3, ADS4, ADS9). Es gilt eine Positivliste: Einen
     * Wert zeigt die Seite nur bei Variablen, die der Core ({@see DEFAULT_ITEMS}) oder das Modul ausdrücklich als sichtbar führt. Alle
     * anderen Namen aus `.env.example`, `config/*.php` und der Umgebung erscheinen ohne Wert. Mailadressen sind verborgen, ausser bei
     * bestätigten Funktionsadressen. Vorgaben und Beispiele folgen denselben Regeln.
     *
     * - `state`: `set`, `empty` oder `unset`
     * - `hidden`: null (Wert sichtbar), `secret`, `person` oder `unlisted` (niemand hat den Wert als sichtbar bestätigt)
     *
     * @return list<array{name: string, group: string, meaning: string|null, state: string, from_file: bool, hidden: string|null, value: string|null, default: string|null, example: string|null}>
     */
    public static function page(): array
    {
        $listed = [];
        foreach ([...self::DEFAULT_ITEMS, ...(array) config('eduksx.system.environment', [])] as $item) {
            if (is_array($item) && is_string($item[0] ?? null)) {
                $listed[$item[0]] ??= $item;
            }
        }
        $examples = self::examples();
        $defaults = self::defaults();
        $set = array_filter(array_map(strval(...), array_keys([...getenv(), ...$_ENV])), fn (string $n): bool => preg_match(self::PREFIXES, $n) === 1 && ! str_ends_with($n, '_FILE'));
        $names = array_values(array_unique([...array_keys($listed), ...array_keys($examples), ...array_keys($defaults), ...$set]));
        $rows = [];
        foreach ($names as $name) {
            $item = $listed[$name] ?? null;
            $raw = self::raw($name);
            $fromFile = ($raw === null || trim($raw) === '') && ! in_array(self::raw($name.'_FILE'), [null, ''], true);
            $state = $fromFile ? 'set' : ($raw === null ? 'unset' : (trim($raw) === '' ? 'empty' : 'set'));
            [$value, $hidden] = self::shown($name, $item, $state === 'set' && ! $fromFile ? (string) $raw : '');
            $rows[] = [
                'name' => $name,
                'group' => is_string($item[1] ?? null) ? $item[1] : 'Weitere',
                'meaning' => is_string($item[3] ?? null) ? $item[3] : null,
                'state' => $state,
                'from_file' => $fromFile,
                'hidden' => $hidden,
                'value' => $value,
                'default' => self::shown($name, $item, $defaults[$name] ?? '')[0],
                'example' => self::shown($name, $item, $examples[$name] ?? '')[0],
            ];
        }

        return $rows;
    }

    /**
     * Was von einem Wert sichtbar ist, und warum er verborgen bleibt.
     *
     * @param  array<array-key, mixed>|null  $item  Eintrag der Positivliste
     * @return array{string|null, string|null}
     */
    private static function shown(string $name, ?array $item, string $value): array
    {
        $kind = $item[4] ?? null;
        $hidden = match (true) {
            self::isSecret($name) || ($item !== null && ($item[2] ?? true) !== false) => 'secret',
            $kind === self::PERSON => 'person',
            $item === null => 'unlisted',
            default => null,
        };
        if ($hidden !== null || $value === '') {
            return [null, $hidden];
        }
        $plain = self::withoutCredentials($value);
        // sieht aus wie ein Schlüssel, egal wie der Name lautet
        $random = str_starts_with($value, 'base64:') || str_contains($value, '-----BEGIN')
            || preg_match('~(?=[A-Za-z0-9+/=_\-]*[A-Za-z])(?=[A-Za-z0-9+/=_\-]*\d)(?<![A-Za-z0-9+/=_\-])(?![0-9a-f]{8}-[0-9a-f]{4}-)[A-Za-z0-9+=_\-]{32,}~', $value) === 1;
        if ($plain === null || $random) {
            return [null, 'secret'];
        }
        if ($kind !== self::FUNCTION_ADDRESS) {
            // «***@» stammt von verborgenen Zugangsdaten in einer Adresse, der Server dahinter bleibt lesbar
            $plain = (string) preg_replace_callback(self::EMAIL, fn (array $m): string => str_contains($m[0], '***@') ? $m[0] : '•••', $plain);
        }

        return [mb_substr($plain, 0, 200), null];
    }

    /** Wert aus der Umgebung ohne Umwandlung von «true» oder «null»; null, wenn nicht gesetzt. */
    private static function raw(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false) {
            $value = $_ENV[$name] ?? null;
        }

        return is_string($value) ? $value : null;
    }

    /** @return array<string, string> Name → Beispiel aus `.env.example`, ohne Kommentare */
    private static function examples(): array
    {
        $path = base_path('.env.example');
        $found = [];
        foreach (is_file($path) ? (array) file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
            if (preg_match('/^#?\s*([A-Z][A-Z0-9_]*)=(.*)$/', trim((string) $line), $m) === 1) {
                $found[$m[1]] ??= trim($m[2], " \t\"'");
            }
        }

        return $found;
    }

    /** @return array<string, string> Name → Vorgabe aus den `env()`-Aufrufen in `config/*.php`, nur einfache Werte */
    private static function defaults(): array
    {
        $found = [];
        foreach (glob(config_path('*.php')) ?: [] as $file) {
            $content = (string) file_get_contents($file);
            preg_match_all("/\\benv\(\s*'([A-Z][A-Z0-9_]*)'(?:\s*,\s*('[^']*'|-?\d+(?:\.\d+)?|true|false)\s*\))?/", $content, $matches, PREG_SET_ORDER);
            foreach ($matches as $m) {
                $found[$m[1]] = ($found[$m[1]] ?? '') !== '' ? $found[$m[1]] : trim($m[2] ?? '', "'");
            }
        }

        return $found;
    }
}
