<?php

namespace EduKSX\Core\System;

/**
 * Werte aus der Umgebung (`.env` bzw. compose) zum Ansehen auf der Systemseite (#93, aus dem Glossary). Nur lesen:
 * Die Anwendung schreibt die Umgebung des Servers nie. Geheimnisse erscheinen nur als «gesetzt / nicht gesetzt»; als
 * geheim gilt, was das Modul so kennzeichnet, und immer jeder Name mit KEY, SECRET, PASS, PWD, TOKEN, DSN, CREDENTIAL,
 * PRIVATE, AUTH, SALT oder COOKIE. In Adressen sind Zugangsdaten, Werte der Abfrage und Anker verborgen; eine Adresse,
 * die sich nicht eindeutig lesen lässt, gilt ganz als geheim (#608). Mit `NAME_FILE` erscheint nur, dass der Wert aus
 * einer Datei kommt, nie Pfad oder Inhalt.
 *
 * Core bringt die gemeinsamen Werte mit ({@see DEFAULT_ITEMS}); das Modul ergänzt eigene über `eduksx.system.environment`
 * (Liste von `[Name, Gruppe, geheim, Bedeutung]`).
 *
 * @experimental
 */
final class EnvironmentOverview
{
    /** @var list<array{0: string, 1: string, 2: bool, 3: string}> Name, Gruppe, geheim, Bedeutung */
    public const DEFAULT_ITEMS = [
        ['APP_ENV', 'Anwendung', false, 'Umgebung (production, test, local)'],
        ['APP_DEBUG', 'Anwendung', false, 'Fehlerdetails anzeigen – im Betrieb immer false'],
        ['APP_URL', 'Anwendung', false, 'öffentliche Adresse der Instanz'],
        ['APP_KEY', 'Anwendung', true, 'Schlüssel für Verschlüsselung und Sitzungen'],
        ['EDUKSX_MODULE', 'Anwendung', false, 'Schlüssel des Moduls im Register'],
        ['EDUKSX_VERSION', 'Anwendung', false, 'Version des Moduls (sonst Datei VERSION)'],
        ['DB_CONNECTION', 'Datenbank', false, 'sqlite oder pgsql'],
        ['DB_HOST', 'Datenbank', false, 'Server von PostgreSQL'],
        ['DB_DATABASE', 'Datenbank', false, 'Datei (SQLite) bzw. Name (PostgreSQL)'],
        ['DB_USERNAME', 'Datenbank', false, 'Zugang zu PostgreSQL'],
        ['DB_PASSWORD', 'Datenbank', true, 'Passwort des Zugangs'],
        ['MAIL_MAILER', 'Mail', false, 'gesetzt = Versand nur über die Umgebung'],
        ['MAIL_HOST', 'Mail', false, 'SMTP-Server'],
        ['MAIL_PASSWORD', 'Mail', true, 'Passwort des SMTP-Zugangs'],
        ['QUEUE_CONNECTION', 'Betrieb', false, 'Warteschlange'],
        ['CACHE_STORE', 'Betrieb', false, 'Zwischenspeicher'],
        ['SESSION_DRIVER', 'Betrieb', false, 'Sitzungen'],
        ['LOG_CHANNEL', 'Betrieb', false, 'Ziel der Protokolle'],
        ['LOG_LEVEL', 'Betrieb', false, 'Stufe der Protokolle'],
        ['EDUKSX_EVENTS_KEYS', 'Plattform', true, 'Schlüssel für Ereignisse (S4)'],
        ['EDUKSX_EVENTS_SOURCES', 'Plattform', false, 'erlaubte Absender der Ereignisse'],
        ['EDUKSX_IDENT_URL', 'Plattform', false, 'Adresse von EduKSX-Ident'],
        ['EDUKSX_IDENT_TOKEN', 'Plattform', true, 'Dienst-Token des Moduls bei Ident'],
        ['EDUKSX_IDENT_HANDOVER_TOKEN', 'Plattform', true, 'Dienst-Token nur für die Übergabe lokaler Rollen an Ident'],
        ['EDUKSX_ACCESS_HANDOVER_ORGANIZATIONS', 'Plattform', false, 'Schulen, die lokale Rollen an Ident übergeben'],
    ];

    private const SECRET_PATTERN = '/(KEY|SECRET|PASS|PWD|_PW$|TOKEN|DSN|CREDENTIAL|PRIVATE|AUTH|SALT|COOKIE)/i';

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
            $secret = $secret || preg_match(self::SECRET_PATTERN, $name) === 1;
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
}
