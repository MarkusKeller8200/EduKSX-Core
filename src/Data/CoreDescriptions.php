<?php

namespace EduKSX\Core\Data;

/**
 * Deutsche Beschreibungen der Tabellen von eduksx/core (DB-Standard A8). Standardspalten stehen in
 * Descriptions::STANDARD und werden hier nicht wiederholt.
 *
 * @internal
 */
final class CoreDescriptions
{
    /** Tabelle → [Kurzbeschreibung, Geltungsbereich, Herkunft/Verwendung]. */
    public const TABLES = [
        'data_changes' => ['Änderung an einem Objekt (Historie)', 'Organisation bzw. Plattform', 'geschrieben von RecordsDataChanges, Grundlage für Verlauf und Auskunft (A7)'],
        'received_events' => ['Empfangenes Plattform-Ereignis', 'Plattform', 'Empfang S4, verhindert doppelte Verarbeitung'],
        'settings' => ['Einstellung des Moduls', 'Plattform', 'gesetzt in der Administration bzw. aus der Umgebung (ST5)'],
        'security_events' => ['Eintrag im Sicherheitsprotokoll', 'Organisation bzw. Plattform', 'geschrieben von SecurityLog, hash-verkettet, Frist 1 Jahr'],
        'mail_log' => ['Versand einer Mail ohne Inhalt', 'Plattform', 'geschrieben beim Versand, Übersicht der Systemseite, Frist 90 Tage'],
        'archive_offers' => ['Archivangebot vor dem Löschen', 'Organisation', '«anbieten, dann löschen» nach B3'],
        'mail_connections' => ['Verbindung für den E-Mail-Versand', 'Plattform', 'eingerichtet in der Administration, geprüft mit einer Testmail'],
        'service_accounts' => ['Servicekonto für Zugriffe von Programmen', 'Organisation bzw. Plattform', 'angelegt in der Administration'],
        'service_account_tokens' => ['Token eines Servicekontos', 'wie das Servicekonto', 'erzeugt in der Administration, geprüft bei jedem Aufruf'],
        'service_account_audit' => ['Protokoll der Servicekonten', 'wie das Servicekonto', 'geschrieben bei Verwaltung und abgelehnten Aufrufen'],
        'role_requests' => ['Antrag auf eine sensible Rolle (Vier-Augen-Prinzip)', 'Organisation', 'gestellt und bestätigt in der Kontoverwaltung'],
        'access_states' => ['Stand der Sperren und Entzüge je Organisation', 'Organisation', 'Kopie des Stands von Ident, nachgeführt durch Meldung und Abgleich (R38)'],
        'access_state_entries' => ['Sperre oder Entzug', 'Organisation', 'Kopie des Stands von Ident, geprüft bei jedem geschützten Zugriff (R38)'],
        'identity_links' => ['Verknüpfung einer Anmeldung beim OIDC-Anbieter mit dem Konto', 'Plattform', 'angelegt bei der ersten Anmeldung über den Anbieter, gelöscht mit dem Konto (Plan OIDC §2)'],
    ];

    /** Tabelle → Spalte → Begriff | [Begriff, Herkunft/Verwendung, Werte]. */
    public const COLUMNS = [
        'data_changes' => [
            'subject_type' => ['Objektart', 'Art des geänderten Objekts'],
            'subject_id' => ['Objekt', 'Verweis auf das geänderte Objekt'],
            'action' => ['Aktion', 'created, updated, deleted, restored'],
            'changes' => ['Änderungen', 'alte und neue Werte nach Datenklasse (B2)'],
            'actor_type' => ['Art der handelnden Stelle', 'Person, Dienst oder System'],
            'actor_id' => ['Handelnde Person', 'Verweis auf Person oder Dienst'],
            'actor_label' => ['Anzeigename', 'nur wenn das Modul eine Anzeige braucht'],
            'source' => ['Quelle', 'Oberfläche, API, Import oder Befehl'],
            'transaction_id' => ['Vorgang', 'fasst Änderungen eines Vorgangs zusammen'],
            'request_id' => ['Anfrage-ID', 'X-Request-Id der Anfrage (API C7)'],
            'schema_version' => ['Schemaversion', 'Version des Formats von «changes»'],
            'occurred_at' => ['Zeitpunkt', 'wann die Änderung geschah'],
        ],
        'received_events' => [
            'type' => ['Ereignisart', 'z. B. ident.user.deleted'],
            'source' => ['Absender', 'Modul, das das Ereignis sandte'],
            'received_at' => ['Empfangen am', 'für die Frist der Idempotenz'],
        ],
        'settings' => [
            'key' => ['Schlüssel', 'Name der Einstellung'],
            'value' => ['Wert', 'JSON, Geheimnisse verschlüsselt'],
        ],
        'security_events' => [
            'occurred_at' => ['Zeitpunkt', 'wann es geschah'],
            'action' => ['Aktion', 'z. B. debug.enabled'],
            'actor_type' => ['Art der handelnden Stelle', 'Person, Dienst oder System'],
            'actor_id' => ['Handelnde Person', 'Verweis, wird beim Löschen der Person entfernt'],
            'actor_ref' => ['Referenz', 'Prüfwert der Person, bleibt nach dem Löschen'],
            'reason' => ['Grund', 'Begründung bzw. Auftragsreferenz, maskiert'],
            'details' => ['Einzelheiten', 'IDs und Kennzahlen, keine Inhalte'],
            'request_id' => ['Anfrage-ID', 'X-Request-Id der Anfrage (API C7)'],
            'previous_hash' => ['Vorheriger Prüfwert', 'Verkettung mit dem vorherigen Eintrag'],
            'hash' => ['Prüfwert', 'SHA-256 über den Eintrag'],
        ],
        'mail_log' => [
            'kind' => ['Art der Mail', 'z. B. Anmeldung oder Benachrichtigung'],
            'recipient' => ['Empfänger', 'maskierte Adresse'],
            'status' => ['Ergebnis', 'Versand', ['sent' => 'versendet', 'failed' => 'fehlgeschlagen']],
            'mailer' => ['Versandweg', 'konfigurierter Mailer'],
            'error' => ['Fehlerart', 'nur die Art, keine Meldung'],
        ],
        'archive_offers' => [
            'kind' => ['Unterlagenart', 'vom Modul festgelegt'],
            'subject_type' => ['Objektart', 'Art der angebotenen Objekte'],
            'subject_ids' => ['Objekte', 'IDs der angebotenen Objekte'],
            'status' => ['Status', 'Entscheid der Schule', ['offered' => 'angeboten', 'taken_over' => 'übernommen', 'not_archival' => 'nicht archivwürdig']],
            'package_path' => ['Ablage des Pakets', 'Pfad auf der Disk, nach dem Entscheid leer'],
            'package_checksum' => ['Prüfsumme', 'SHA-256 über die Prüfsummen-Datei'],
            'file_count' => ['Anzahl Dateien', 'Dateien im Paket ohne Verzeichnis'],
            'offered_at' => ['Angeboten am', 'Beginn der Frist für die Antwort'],
            'reminded_at' => ['Erinnert am', 'letzte Erinnerung ohne Antwort'],
            'reminder_count' => ['Anzahl Erinnerungen', 'ohne Antwort'],
            'decided_by_id' => ['Entschieden von', 'Verweis auf die Person der Schule'],
            'decided_at' => ['Entschieden am', 'Zeitpunkt des Entscheids'],
            'decision_note' => ['Bemerkung', 'Freitext zum Entscheid'],
            'deleted_records_at' => ['Unterlagen gelöscht am', 'nach dem Entscheid'],
        ],
        'mail_connections' => [
            'name' => ['Bezeichnung', 'in der Administration gewählt'],
            'provider' => ['Anbieter', 'Versandweg', ['smtp' => 'SMTP-Server', 'microsoft' => 'Microsoft 365 (Graph)', 'google' => 'Google Workspace (Gmail-API)', 'log' => 'nur Protokoll']],
            'is_default' => ['Standard', 'genau eine Verbindung'],
            'is_active' => ['Aktiv', 'inaktive Verbindungen versenden nicht'],
            'host' => ['Server', 'SMTP-Server'],
            'port' => ['Port', 'SMTP-Port'],
            'encryption' => ['Verschlüsselung', 'SMTP', ['none' => 'keine', 'starttls' => 'STARTTLS', 'tls' => 'SSL/TLS']],
            'username' => ['Benutzer', 'Anmeldung beim SMTP-Server'],
            'tenant_id' => ['Mandant', 'Microsoft Entra ID'],
            'client_id' => ['Client-ID', 'App-Registrierung bzw. Dienstkonto'],
            'credentials' => ['Zugangsdaten', 'Passwort, Client-Secret oder Schlüssel, verschlüsselt'],
            'from_address' => ['Absender', 'Adresse im Feld «Von»'],
            'from_name' => ['Absendername', 'Name im Feld «Von»'],
            'reply_to' => ['Antwortadresse', 'Reply-To, wenn die Mail keine setzt'],
            'signature' => ['Signatur', 'an jede Mail angehängt'],
            'signature_format' => ['Format der Signatur', 'Text oder HTML', ['text' => 'Text', 'html' => 'HTML']],
            'verified_at' => ['Geprüft am', 'letzte erfolgreiche Testmail, jede Änderung setzt zurück'],
        ],
        'service_accounts' => [
            'name' => ['Name', 'Eingabe in der Administration'],
            'purpose' => ['Zweck', 'Eingabe in der Administration'],
            'responsible_user_id' => ['Verantwortliche Person', 'Verweis auf das Konto'],
            'status' => ['Status', 'aktiv oder gesperrt', ['active' => 'aktiv', 'disabled' => 'gesperrt']],
            'scopes' => ['Berechtigungen', 'Scopes innerhalb der eigenen Rechte'],
        ],
        'service_account_tokens' => [
            'service_account_id' => ['Servicekonto', 'Verweis auf das Servicekonto'],
            'name' => ['Bezeichnung', 'Eingabe in der Administration'],
            'token_hash' => ['Token-Prüfwert', 'SHA-256, das Token selbst wird nicht gespeichert'],
            'prefix' => ['Präfix', 'erkennbarer Anfang des Tokens'],
            'expires_at' => ['Gültig bis', 'höchstens 365 Tage'],
            'last_used_at' => ['Zuletzt verwendet', 'beim Aufruf gesetzt'],
            'revoked_at' => ['Widerrufen am', 'in der Administration'],
        ],
        'service_account_audit' => [
            'service_account_id' => ['Servicekonto', 'Verweis, bleibt nach dem Löschen'],
            'token_id' => ['Token', 'Verweis, bleibt nach dem Löschen'],
            'actor_id' => ['Handelnde Person', 'Verweis auf das Konto'],
            'actor_label' => ['Anzeigename', 'zur Zeit der Handlung'],
            'action' => ['Aktion', 'z. B. Token erzeugt'],
            'details' => ['Einzelheiten', 'IDs und Kennzahlen'],
            'result' => ['Ergebnis', 'erlaubt oder abgelehnt', ['ok' => 'erlaubt', 'denied' => 'abgelehnt']],
        ],
        'role_requests' => [
            'target_user_id' => ['Zielperson', 'Verweis auf das Konto, das die Rolle erhalten soll'],
            'requested_role' => ['Beantragte Rolle', 'Rollenname des Moduls'],
            'previous_role' => ['Bisherige Rolle', 'Rolle beim Antrag'],
            'mandate_reference' => ['Auftragsreferenz', 'Geschäfts- oder Beschlussnummer, keine Namen'],
            'requested_by_id' => ['Beantragt von', 'Verweis auf das Konto'],
            'status' => ['Status', 'Ablauf des Antrags', ['pending' => 'offen', 'approved' => 'bestätigt', 'rejected' => 'abgelehnt', 'expired' => 'verfallen']],
            'decided_by_id' => ['Entschieden von', 'Verweis auf das Konto der zweiten Person'],
            'decided_at' => ['Entschieden am', 'Zeitpunkt des Entscheids'],
            'expires_at' => ['Verfällt am', 'nach 7 Tagen ohne Entscheid'],
        ],
        'access_states' => [
            'security_version' => ['Sicherheitsversion', 'letzte lückenlos bekannte Version von Ident'],
            'configuration_version' => ['Konfigurationsversion', 'freigegebene Version der Berechtigungskonfiguration'],
            'synced_at' => ['Abgeglichen am', 'letzter erfolgreicher Abgleich mit Ident'],
            'gap_at' => ['Lücke seit', 'Lücke in der Versionsfolge, bis ein Abgleich sie schliesst'],
            'purge_at' => ['Löschen ab', 'gesetzt, wenn Ident die Organisation als gelöscht meldet (E57)'],
        ],
        'identity_links' => [
            'issuer' => ['Aussteller', 'Adresse des OIDC-Anbieters (iss)'],
            'subject' => ['Subjekt', 'Kennung der Person beim Anbieter (sub); nie Name oder E-Mail-Adresse'],
            'account_id' => ['Konto', 'Verweis auf das Konto im Modul'],
            'tenant_id' => ['Mandant', 'nur bei Entra: Mandanten-ID (tid)'],
            'object_id' => ['Objekt-ID', 'nur bei Entra: Objekt-ID der Person (oid)'],
            'linked_at' => ['Verknüpft am', 'Zeitpunkt der Verknüpfung, für die Übergangsfrist (AN5)'],
        ],
        'access_state_entries' => [
            'kind' => ['Art', 'worauf sich der Eintrag bezieht', ['account' => 'Konto', 'assignment' => 'Zuweisung', 'role' => 'Funktionsrolle', 'guest_session' => 'Gastsitzung', 'configuration' => 'Berechtigungskonfiguration', 'module' => 'Modul']],
            'entry_id' => ['Technische ID', 'Konto-ID, Zuweisungs-ID, Rollenschlüssel, Sitzungs-ID, Version oder Modulschlüssel; nie ein Name'],
            'effect' => ['Wirkung', 'Meldung von Ident', ['locked' => 'gesperrt', 'unlocked' => 'Sperre aufgehoben', 'revoked' => 'entzogen', 'replaced' => 'neue Version veröffentlicht']],
            'security_version' => ['Sicherheitsversion', 'Version, mit der die Änderung wirksam wurde'],
            'effective_at' => ['Wirksam ab', 'Zeitpunkt laut Ident, leer bei einer Meldung ohne Zeitpunkt'],
            'purge_at' => ['Löschen ab', 'gesetzt, wenn Ident das Konto oder die Organisation als gelöscht meldet (E57)'],
        ],
    ];
}
