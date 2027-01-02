<?php

namespace EduKSX\Core\Database;

use Illuminate\Support\Facades\Schema;

/**
 * Tabellenart je Tabelle und Prüfung der Pflichtspalten nach DB-Standard A3a (DB-E14). Das Modul legt die Art für
 * alle eigenen Tabellen fest, z. B. im AppServiceProvider:
 *
 *     TableKinds::define([
 *         'terms' => TableKind::Organization,
 *         'term_tag' => TableKind::Link,
 *         'term_translations' => TableKind::Translation,
 *         'term_reviews' => ['kind' => TableKind::Organization, 'immutable' => true],   // ohne lock_version
 *     ]);
 *
 * Der Konformitätstest (assertRequiredColumnsConform) meldet Tabellen ohne Art und fehlende Pflichtspalten.
 *
 * @api
 */
final class TableKinds
{
    /** Ab dieser Version des DB-Standards gelten die Pflichtspalten (E5: erst nach Übernahme im Modul). */
    public const SINCE = '1.4';

    /**
     * Tabellen von eduksx/core: übernommen aus bestehenden Modulen und deshalb noch nicht nach A3a; der
     * Konformitätstest im Modul prüft sie nicht. Angleichung mit einer späteren Core-Version.
     */
    public const CORE = [
        'data_changes', 'received_events', 'settings', 'security_events', 'mail_log',
        'service_accounts', 'service_account_tokens', 'service_account_audit', 'service_account_audit_holds', 'role_requests',
    ];

    /** Tabellen von eduksx/core, die A3a erfüllen und im Modul mitgeprüft werden. */
    public const CORE_KINDS = [
        'archive_offers' => TableKind::Main,
        'mail_connections' => TableKind::Main,
        'event_outbox' => TableKind::Helper,            // ausgehende Ereignisse (#591): nur Kennungen, 30 Tage nach der Zustellung gelöscht
        'idempotency_keys' => TableKind::Helper,        // wiederholte API-Anfragen (#655): Prüfwerte und verschlüsselte Antwort, 24 Stunden
        'access_states' => TableKind::Helper,           // Kopie des Sperrstands von Ident (R38), keine Fachdaten
        'access_state_entries' => TableKind::Helper,
        'guest_accesses' => TableKind::Helper,          // Zugang ohne Konto (R13): nur Hashes und Verweise, keine Fachdaten
        'guest_access_codes' => TableKind::Helper,
        'guest_access_sessions' => TableKind::Helper,
        'guest_access_steps' => TableKind::Helper,      // zusätzlicher Code in der Sitzung (#570)
        'guest_access_entries' => TableKind::Helper,    // Freigabe nach UT9 g (#570)
        'access_assignments' => TableKind::Organization,   // lokale Zuweisungen ohne Ident (Etappe 2b)
        'access_platform_assignments' => TableKind::Helper,   // Plattformrollen ohne Ident (#292): ohne Organisation, eigener Kontext (R45)
        'access_rest_register' => TableKind::Helper,       // Stand des Ruheregisters (#442): eine Zeile, keine Personendaten
        'erasure_register_state' => TableKind::Helper,     // Stand des Löschregisters (#653): eine Zeile, keine Personendaten
        'access_ident_transitions' => TableKind::Helper,   // Organisationen, die Ident führt, mit Beginn der Frist (#442): keine Personendaten
        'access_platform_audit_requests' => TableKind::Helper,   // Auskunft zu zweit aus dem Protokoll der Plattform (RO16 PP6, #343): ohne Organisation, höchstens 24 h
        'access_closed_audit_requests' => TableKind::Helper,   // Auskunft und Herausgabe nach der Löschung einer Organisation, zu zweit (#437, AI8): höchstens 24 h
        'security_closed_organizations' => TableKind::Helper,   // Weisung und Schliessung des Protokolls (#437, AI8): nur Organisation und Geschäftsnummer
        'access_role_proposals' => TableKind::Helper,         // Vorschläge aus der Übernahme bestehender Rollen (#292); ohne Organisation bei Plattformrollen
        'access_emergency_grants' => TableKind::Helper,       // Notfallzugriff des Plattformbetriebs (#316): Verweise, Anlass und Auftragsreferenz, keine Fachdaten
        'access_platform_cutover_marks' => TableKind::Helper,   // Bestätigungen und Freigabe vor dem Wechsel zu Ident (#563): Konto und Zeitpunkt, höchstens 7 Tage
        'access_mappings' => TableKind::Organization,      // Versionen der anpassbaren Zuordnung (Etappe 2c)
        'access_custom_roles' => TableKind::Organization,   // eigene Rollen der Schule (Etappe 2c)
        'access_manifest_releases' => TableKind::Organization,   // freigegebener Stand des Manifests je Organisation (Etappe 2c)
        'auth_mode_changes' => TableKind::Helper,       // Anmeldemodus (#189); nur anhängen, ohne Konto-ID
        'auth_local_holds' => TableKind::Helper,        // gesperrte Konten nach dem Notausgang ohne Rückweg (#645)
        'auth_passkey_enforcement_changes' => TableKind::Helper,   // Stand der Passkey-Durchsetzung (#396); nur anhängen, ohne Konto-ID
        'auth_passkey_requirement_changes' => TableKind::Helper,   // Stand der Passkey-Pflicht für lokale Konten (#424); nur anhängen, ohne Konto-ID
        'account_passkey_states' => TableKind::Helper,  // Ausnahme oder Deaktivierung (#424): ohne Fremdschlüssel (Kontomodell im Modul), ohne Grund
        'account_passkey_links' => TableKind::Helper,   // offene Links zur Einrichtung (#424): 60 Minuten, nur als Hash
        'auth_student_passkey_changes' => TableKind::Helper,   // Stand der Passkey-Pflicht für Lernende (#424); nur anhängen, ohne Konto-ID
        'account_student_passkey_requests' => TableKind::Helper,   // Anfragen am Gerät (#424): 15 Minuten, Kennzahl nur als Hash
        'account_student_passkey_resets' => TableKind::Helper,   // «zurückgesetzt am» (#424, PL9): bleibt mit dem Konto, ohne Fremdschlüssel
        'auth_student_password_groups' => TableKind::Helper,   // Klassen mit Freigabe vergessener Passwörter (#677)
        'account_student_password_requests' => TableKind::Helper,   // Anfragen am Gerät (#677): 15 Minuten, Kennzahl nur als Hash
        'account_student_password_resets' => TableKind::Helper,   // «Passwort zurückgesetzt am» (#677, PL9): bleibt mit dem Konto
        'security_holds' => TableKind::Helper,          // Halt im Sicherheitsprotokoll (#188): Geschäftsnummer und Überprüfung, keine Fachdaten
        'security_hold_entries' => TableKind::Helper,
        'service_account_audit_holds' => TableKind::Helper,
        'security_hold_requests' => TableKind::Helper,  // Antrag auf einen Halt, bestätigt durch eine zweite Person (E76)
        'command_requests' => TableKind::Helper,        // Antrag für einen heiklen Befehl auf dem Server (#555): höchstens 7 Tage, nur Verweise
        'security_target_ends' => TableKind::Helper,    // Ende eines Ziels für die Frist im Sicherheitsprotokoll (#188)
        'processing_restriction_watch' => TableKind::Helper,   // Beobachtung von Schalter und Manifest für die Sperrfrist (#340): keine Personendaten
        'processing_restrictions' => TableKind::Helper,   // eingeschränkte Bearbeitung (E84): technische ID und Geschäftsnummer, keine Fachdaten
        'processing_restriction_graces' => TableKind::Helper,   // Nachfrist nach dem Aufheben (B13 EB6, #523)
        'disclosure_requests' => TableKind::Helper,   // Gesuche um Auskunft (#681): kurzlebig, ohne Inhalt und Fremdschlüssel
        'account_factor_resets' => TableKind::Helper,   // Zurücksetzen eines zweiten Faktors (#95): kurzlebig, ohne Fremdschlüssel (Kontomodell im Modul)
        'account_requests' => TableKind::Helper,        // Einladung/Registrierung bis zum Konto (#354): kurzlebig, ohne Organisation bei der Plattform
        'auth_passkeys' => TableKind::Helper,           // Passkeys (#351): ohne Fremdschlüssel (Kontomodell im Modul)
        'auth_sign_in_marks' => TableKind::Helper,      // bekannte Umgebungen eines Kontos (#385): nur HMAC, Ländercode und Monat, höchstens 180 Tage
        'federation_logout_marks' => TableKind::Helper, // Abmeldungen vom Anbieter (#415); nur HMAC-Werte, 24 Stunden
        'identity_link_blocks' => TableKind::Helper,    // Neuverknüpfen gesperrt bis zur Freigabe (#453); ohne Kennung der Identität
        'identity_link_requests' => TableKind::Helper,   // Anfragen an die Kontoverwaltung nach dem Lösen (#500), nur als HMAC
        'identity_link_block_identities' => TableKind::Helper,   // gelöste Identitäten zu einer Sperre (#497), nur als HMAC
        'identity_profile_refreshes' => TableKind::Helper,   // Angaben aus Ident nachführen (#686); nie Werte
        'identity_links' => TableKind::Helper,          // Anmeldung → Konto des Moduls; ohne Fremdschlüssel (Kontomodell im Modul)
        'ident_reconciliation_marks' => TableKind::Helper,     // Bestandsabgleich (#310): Vermerke aus Schritt 1, ohne Subjekt
        'ident_reconciliation_runs' => TableKind::Helper,      // Läufe mit Zahlen, keine Personendaten
        'ident_reconciliation_settings' => TableKind::Helper,  // Schwellen der Notbremse, offener Pflichtlauf
        // Referenzlisten (#676): Aufbau nach E4a mit fortlaufender ID, global mit eigenen Einträgen der Organisationen; öffentliche Listen
        'countries' => TableKind::Helper,
        'languages' => TableKind::Helper,
        'cantons' => TableKind::Helper,
        'municipalities' => TableKind::Helper,
        'localities' => TableKind::Helper,
        'reference_entry_states' => TableKind::Helper,         // Aktivierung je Organisation, ohne Zeile gilt die Vorgabe
        'reference_releases' => TableKind::Helper,             // Stand je Liste mit Bericht
    ];

    /** @var array<string, array{kind: TableKind, immutable: bool}> */
    private static array $map = [];

    /** @param  array<string, TableKind|string|array{kind: TableKind|string, immutable?: bool}>  $map */
    public static function define(array $map): void
    {
        foreach ($map as $table => $definition) {
            $kind = is_array($definition) ? $definition['kind'] : $definition;
            self::$map[$table] = [
                'kind' => $kind instanceof TableKind ? $kind : TableKind::from($kind),
                'immutable' => is_array($definition) && (bool) ($definition['immutable'] ?? false),
            ];
        }
    }

    /** Nur für Tests. */
    public static function reset(): void
    {
        self::$map = [];
    }

    public static function of(string $table): ?TableKind
    {
        return self::$map[$table]['kind'] ?? self::CORE_KINDS[$table] ?? null;
    }

    /**
     * Pflichtspalten einer Tabelle nach A3a prüfen. Gibt die Probleme als Text zurück (leer = in Ordnung).
     *
     * @return list<string>
     */
    public static function problems(string $table): array
    {
        $definition = self::$map[$table] ?? (isset(self::CORE_KINDS[$table]) ? ['kind' => self::CORE_KINDS[$table], 'immutable' => false] : null);
        if ($definition === null) {
            return ["Tabelle «{$table}»: Tabellenart fehlt (TableKinds::define, A3a)."];
        }
        $kind = $definition['kind'];
        if ($kind === TableKind::Helper) {
            return [];
        }

        /** @var array<string, array{type_name: string, nullable: bool}> $columns */
        $columns = [];
        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = ['type_name' => strtolower((string) $column['type_name']), 'nullable' => (bool) $column['nullable']];
        }
        $problems = [];
        $require = function (array $names) use ($columns, $table, $kind, &$problems): void {
            foreach ($names as $name) {
                if (! isset($columns[$name])) {
                    $problems[] = "Tabelle «{$table}» ({$kind->label()}): Pflichtspalte «{$name}» fehlt (A3a).";
                }
            }
        };
        $notNull = function (string $name) use ($columns, $table, &$problems): void {
            if (isset($columns[$name]) && $columns[$name]['nullable']) {
                $problems[] = "Tabelle «{$table}»: «{$name}» muss NOT NULL sein (A3a, B1).";
            }
        };
        $idInteger = isset($columns['id']) && self::isInteger($columns['id']['type_name']);

        if ($kind->isMain()) {
            $require(['id', 'created_at', 'created_by_id', 'updated_at', 'updated_by_id']);
            if (! $definition['immutable']) {
                $require(['lock_version']);
            }
            if (isset($columns['deleted_at'])) {
                $require(['deleted_by_id']);
            }
            if (isset($columns['id']) && $idInteger) {
                $problems[] = "Tabelle «{$table}»: «id» muss eine UUID sein, keine fortlaufende Zahl (A3, E4).";
            }
            if ($kind === TableKind::Organization) {
                $require(['organization_id']);
                $notNull('organization_id');
            }
            if ($kind === TableKind::Personal) {
                $require(['user_id']);
                $notNull('user_id');
            }
        }

        if ($kind === TableKind::Link) {
            $require(['id', 'created_at', 'created_by_id']);
            if (! self::hasUniquePairOfForeignKeys($table)) {
                $problems[] = "Tabelle «{$table}»: Verknüpfung ohne UNIQUE über das Paar der Fremdschlüssel (A3a).";
            }
        }

        if ($kind === TableKind::Translation) {
            $object = (string) preg_replace('/_translations$/', '', $table);
            if ($object === $table) {
                $problems[] = "Tabelle «{$table}»: Übersetzungen heissen «<objekt>_translations» (A3a, D1).";
            }
            $require(['id', $object.'_id', 'locale', 'translation_status', 'reviewed_by_id', 'reviewed_at', 'created_at', 'updated_at']);
            if (! self::hasUnique($table, [$object.'_id', 'locale'])) {
                $problems[] = "Tabelle «{$table}»: UNIQUE ({$object}_id, locale) fehlt (A3a, D1).";
            }
        }

        if ($kind === TableKind::Log) {
            $require(['id', 'event_id', 'occurred_at']);
            if (isset($columns['updated_at'])) {
                $problems[] = "Tabelle «{$table}»: Protokoll mit «updated_at» – Protokolle sind unveränderlich (A3a, A7).";
            }
        }

        if (in_array($kind, [TableKind::Link, TableKind::Log], true) && isset($columns['id']) && ! $idInteger) {
            $problems[] = "Tabelle «{$table}»: «id» als fortlaufende Zahl erwartet (A3a).";
        }

        return $problems;
    }

    /** Gilt A3a für das Modul? Erst ab der Version des DB-Standards, die es übernommen hat (E5). */
    public static function appliesTo(string $dbStandard): bool
    {
        return version_compare($dbStandard, self::SINCE, '>=');
    }

    private static function isInteger(string $type): bool
    {
        return in_array($type, ['integer', 'int', 'int4', 'int8', 'bigint', 'smallint', 'int2'], true);
    }

    private static function hasUniquePairOfForeignKeys(string $table): bool
    {
        $foreign = [];
        foreach (Schema::getForeignKeys($table) as $key) {
            foreach ($key['columns'] as $column) {
                $foreign[] = $column;
            }
        }
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['unique'] || $index['primary']) && count($index['columns']) >= 2
                && array_diff($index['columns'], $foreign) === []) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $columns */
    private static function hasUnique(string $table, array $columns): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['unique'] || $index['primary']) && $index['columns'] === $columns) {
                return true;
            }
        }

        return false;
    }
}
