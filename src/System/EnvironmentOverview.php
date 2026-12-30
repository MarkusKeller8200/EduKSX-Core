<?php

namespace EduKSX\Core\System;

/**
 * Werte aus der Umgebung (`.env` bzw. compose) zum Ansehen auf der Systemseite (#93, aus dem Glossary). Nur lesen:
 * Die Anwendung schreibt die Umgebung des Servers nie. Geheimnisse erscheinen nur als «gesetzt / nicht gesetzt»; als
 * geheim gilt, was das Modul so kennzeichnet, und immer jeder Name mit KEY, SECRET, PASS, PWD, TOKEN, DSN, CREDENTIAL,
 * PRIVATE, AUTH, SALT oder COOKIE. Zugangsdaten in Adressen (`user:pass@`) werden ausgeblendet. Mit `NAME_FILE`
 * erscheint nur, dass der Wert aus einer Datei kommt, nie Pfad oder Inhalt.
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
            $out[] = [
                'name' => $name,
                'group' => $group,
                'secret' => $secret,
                'meaning' => $meaning,
                'set' => $set,
                'from_file' => $fromFile,
                'value' => $set && ! $secret && ! $fromFile ? self::withoutUserinfo(mb_substr((string) $value, 0, 200)) : null,
            ];
        }

        return $out;
    }

    /** Zugangsdaten in Adressen (`scheme://user:pass@host`) ausblenden. */
    private static function withoutUserinfo(string $value): string
    {
        return (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@\s]*@#i', '$1***@', $value);
    }
}
