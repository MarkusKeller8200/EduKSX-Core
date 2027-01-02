<?php

namespace EduKSX\Core\Data;

/**
 * Datenklasse je Spalte (DB-Standard B2). Das Modul legt sie für alle eigenen Tabellen fest, z. B. im
 * AppServiceProvider:
 *
 *     DataClasses::define([
 *         'terms' => ['id' => DataClass::Internal, 'name' => DataClass::Public, 'note' => 'internal'],
 *     ]);
 *
 * Daraus folgen die Regeln der Historie (data_changes), später Export und Löschung. Unbekannte Spalten gelten
 * vorsichtig als personenbezogen; der Konformitätstest (assertDataClassesComplete) meldet sie.
 *
 * @api
 */
final class DataClasses
{
    /**
     * Tabellen des Frameworks ohne Fachdaten (Sitzungen, Warteschlange, Zwischenspeicher). Sie brauchen weder
     * Datenklassen noch einen Zweck; die Konformitätstests und `Purposes` überspringen sie.
     *
     * @experimental seit #187, Umfang mit dem Glossary abgeglichen
     */
    public const FRAMEWORK = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'password_reset_tokens',
    ];

    /** Tabellen von eduksx/core selbst. */
    public const CORE = [
        'data_changes' => [
            'id' => DataClass::Internal,
            'event_id' => DataClass::Internal,
            'subject_type' => DataClass::Internal,
            'subject_id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'action' => DataClass::Internal,
            'changes' => DataClass::Internal,
            'actor_type' => DataClass::Internal,
            'actor_id' => DataClass::Internal,
            'actor_label' => DataClass::Personal,
            'source' => DataClass::Internal,
            'transaction_id' => DataClass::Internal,
            'request_id' => DataClass::Internal,
            'schema_version' => DataClass::Internal,
            'occurred_at' => DataClass::Internal,
        ],
        'received_events' => [
            'event_id' => DataClass::Internal,
            'type' => DataClass::Internal,
            'source' => DataClass::Internal,
            'received_at' => DataClass::Internal,
        ],
        'idempotency_keys' => [
            'id' => DataClass::Internal,
            'scope_key' => DataClass::Internal,       // Prüfwert mit App-Schlüssel
            'organization_id' => DataClass::Internal,
            'fingerprint' => DataClass::Internal,     // Prüfwert mit App-Schlüssel
            'claim' => DataClass::Internal,
            'status' => DataClass::Internal,
            'locked_until' => DataClass::Internal,
            'response_status' => DataClass::Internal,
            'response' => DataClass::Sensitive,       // verschlüsselt; der Core kennt den Inhalt nicht, darum die höchste Klasse mit Personenbezug
            'created_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
        ],
        'event_outbox' => [
            'id' => DataClass::Internal,
            'event_id' => DataClass::Internal,
            'recipient' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'type' => DataClass::Internal,
            'subject' => DataClass::Personal,      // Kennung des Datensatzes, kann auf eine Person zeigen
            'data' => DataClass::Personal,         // nur Kennungen, auch das Pseudonym einer Person
            'occurred_at' => DataClass::Internal,
            'attempts' => DataClass::Internal,
            'next_attempt_at' => DataClass::Internal,
            'delivered_at' => DataClass::Internal,
            'failed_at' => DataClass::Internal,
            'last_error' => DataClass::Internal,
        ],
        'settings' => [
            'key' => DataClass::Internal,
            'value' => DataClass::Secret,          // kann verschlüsselte Geheimnisse enthalten
            'updated_by_id' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'security_events' => [
            'id' => DataClass::Internal,
            'event_id' => DataClass::Internal,
            'occurred_at' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'action' => DataClass::Internal,
            'actor_type' => DataClass::Internal,
            'actor_id' => DataClass::Internal,
            'actor_ref' => DataClass::Internal,
            'reason' => DataClass::Internal,
            'details' => DataClass::Internal,
            'request_id' => DataClass::Internal,
            'previous_hash' => DataClass::Internal,
            'hash' => DataClass::Internal,
            'target_type' => DataClass::Internal,
            'target_id' => DataClass::Internal,
            'target_ref' => DataClass::Internal,
            'result' => DataClass::Internal,
            'hash_version' => DataClass::Internal,
            'erased_at' => DataClass::Internal,
            'erasable_value' => DataClass::Personal,
            'erasable_salt' => DataClass::Internal,
            'actor_salt' => DataClass::Internal,
            'target_salt' => DataClass::Internal,
        ],
        'security_holds' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'case_ref' => DataClass::Personal,
            'responsible_id' => DataClass::Personal,
            'review_on' => DataClass::Internal,
            'released_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'security_hold_entries' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'security_hold_id' => DataClass::Internal,
            'security_event_id' => DataClass::Internal,
            'forget_mode' => DataClass::Internal,
            'clear_erasable' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'processing_restriction_watch' => [   // Beobachtung der Konfiguration für die Sperrfrist (#340): keine Personendaten
            'key' => DataClass::Internal,
            'mappings_enabled' => DataClass::Internal,
            'mappings_switched_at' => DataClass::Internal,
            'restrict_fingerprint' => DataClass::Internal,
            'restrict_changed_at' => DataClass::Internal,
            'observed_at' => DataClass::Internal,
        ],
        'processing_restrictions' => [   // eingeschränkte Bearbeitung (E84): Verweis auf den Datensatz, Geschäftsnummer, handelnde Konten
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'resource' => DataClass::Internal,
            'record_id' => DataClass::Personal,
            'case_ref' => DataClass::Personal,
            'review_on' => DataClass::Internal,
            'review_reported_at' => DataClass::Internal,
            'escalated_at' => DataClass::Internal,
            'restricted_by_id' => DataClass::Personal,
            'lift_requested_by_id' => DataClass::Personal,
            'lift_requested_at' => DataClass::Internal,
            'deletion_due_on' => DataClass::Internal,
            'extension_on' => DataClass::Internal,
            'extension_reason' => DataClass::Internal,
            'extension_requested_by_id' => DataClass::Personal,
            'extension_requested_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'processing_restriction_graces' => [   // Nachfrist vor der Löschung (B13 EB6, #523): Verweis auf den Datensatz, Geschäftsnummern
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'resource' => DataClass::Internal,
            'record_id' => DataClass::Personal,
            'case_refs' => DataClass::Personal,
            'lifted_on' => DataClass::Internal,
            'deletion_due_on' => DataClass::Internal,
            'remaining_days' => DataClass::Internal,
            'ends_on' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'security_hold_requests' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'security_hold_id' => DataClass::Internal,
            'step' => DataClass::Internal,
            'state' => DataClass::Internal,
            'payload' => DataClass::Personal,
            'requested_by_id' => DataClass::Personal,
            'decided_by_id' => DataClass::Personal,
            'decided_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'access_platform_cutover_marks' => [   // Wechsel zu Ident (#563): wer die Betriebsrolle bestätigt hat, höchstens 7 Tage
            'id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'account_id' => DataClass::Personal,
            'mode' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
        ],
        'command_requests' => [   // Antrag für einen heiklen Befehl (#555): Konto und Kürzel, höchstens 7 Tage
            'id' => DataClass::Internal,
            'command' => DataClass::Internal,
            'step' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account' => DataClass::Personal,
            'reference' => DataClass::Internal,
            'requested_by' => DataClass::Personal,
            'request_key' => DataClass::Personal,
            'created_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
        ],
        'security_target_ends' => [
            'id' => DataClass::Internal,
            'target_type' => DataClass::Internal,
            'target_id' => DataClass::Internal,
            'ended_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'mail_log' => [
            'id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'recipient' => DataClass::Personal,    // maskiert (m***@domain)
            'status' => DataClass::Internal,
            'mailer' => DataClass::Internal,
            'error' => DataClass::Internal,        // nur Art des Fehlers, keine Meldung
        ],
        'archive_offers' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'subject_type' => DataClass::Internal,
            'subject_ids' => DataClass::Internal,
            'status' => DataClass::Internal,
            'package_path' => DataClass::Internal,
            'package_checksum' => DataClass::Internal,
            'file_count' => DataClass::Internal,
            'offered_at' => DataClass::Internal,
            'reminded_at' => DataClass::Internal,
            'reminder_count' => DataClass::Internal,
            'decided_by_id' => DataClass::Internal,
            'decided_at' => DataClass::Internal,
            'decision_note' => DataClass::Personal,  // Freitext der Schule
            'deleted_records_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Internal,
            'lock_version' => DataClass::Internal,
        ],
        'mail_connections' => [
            'id' => DataClass::Internal,
            'name' => DataClass::Internal,
            'provider' => DataClass::Internal,
            'is_default' => DataClass::Internal,
            'is_active' => DataClass::Internal,
            'host' => DataClass::Internal,
            'port' => DataClass::Internal,
            'encryption' => DataClass::Internal,
            'username' => DataClass::Personal,    // Konto beim Anbieter, oft eine Adresse
            'tenant_id' => DataClass::Internal,
            'client_id' => DataClass::Internal,
            'auth_method' => DataClass::Internal,
            'credentials' => DataClass::Secret,   // verschlüsselt mit APP_KEY, nie ausgegeben
            'sign_in_required_at' => DataClass::Internal,
            'from_address' => DataClass::Personal,
            'from_name' => DataClass::Personal,
            'reply_to' => DataClass::Personal,
            'signature' => DataClass::Personal,   // Name, Funktion, Telefon
            'signature_format' => DataClass::Internal,
            'verified_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Internal,
            'lock_version' => DataClass::Internal,
        ],
        'service_accounts' => [
            'id' => DataClass::Internal,
            'name' => DataClass::Internal,
            'purpose' => DataClass::Internal,
            'responsible_user_id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'status' => DataClass::Internal,
            'scopes' => DataClass::Internal,
            'responsible_lost_at' => DataClass::Internal,
            'responsible_proposed_id' => DataClass::Internal,
            'responsible_proposed_at' => DataClass::Internal,
            'responsible_proposed_as_deputy' => DataClass::Internal,
            'responsible_locked_since' => DataClass::Internal,
            'responsible_lock_ended_at' => DataClass::Internal,
            'rests_since' => DataClass::Internal,
            'deputy_user_id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'service_account_tokens' => [
            'id' => DataClass::Internal,
            'service_account_id' => DataClass::Internal,
            'name' => DataClass::Internal,
            'token_hash' => DataClass::Secret,
            'prefix' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'last_used_at' => DataClass::Internal,
            'revoked_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'service_account_audit' => [
            'id' => DataClass::Internal,
            'event_id' => DataClass::Internal,
            'service_account_id' => DataClass::Internal,
            'token_id' => DataClass::Internal,
            'actor_id' => DataClass::Internal,
            'actor_label' => DataClass::Personal,
            'organization_id' => DataClass::Internal,
            'action' => DataClass::Internal,
            'details' => DataClass::Internal,
            'result' => DataClass::Internal,
            'created_at' => DataClass::Internal,
        ],
        'service_account_audit_holds' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'security_hold_id' => DataClass::Internal,
            'service_account_audit_id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'role_requests' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'target_user_id' => DataClass::Internal,
            'requested_role' => DataClass::Internal,
            'previous_role' => DataClass::Internal,
            'mandate_reference' => DataClass::Internal,   // Geschäftsnummer, keine Namen
            'reason' => DataClass::Personal,   // nie in der Historie
            'requested_by_id' => DataClass::Internal,
            'status' => DataClass::Internal,
            'decided_by_id' => DataClass::Internal,
            'decided_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'lock_version' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'disclosure_requests' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'case_reference' => DataClass::Internal,
            'identity_check' => DataClass::Internal,
            'status' => DataClass::Internal,
            'requested_by_id' => DataClass::Internal,
            'confirmed_by_id' => DataClass::Internal,
            'decision' => DataClass::Internal,
            'handover' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'account_factor_resets' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'status' => DataClass::Internal,
            'requested_by_id' => DataClass::Internal,
            'confirmed_by_id' => DataClass::Internal,
            'token_hash' => DataClass::Internal,       // Hash des Links, nie der Link
            'code_hash' => DataClass::Internal,        // Hash des Codes, nie der Code
            'attempts' => DataClass::Internal,
            'reset_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'account_passkey_links' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'purpose' => DataClass::Internal,
            'token_hash' => DataClass::Internal,
            'attempts' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
        ],
        'account_passkey_states' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'exception_until' => DataClass::Internal,
            'exception_by_id' => DataClass::Internal,
            'exception_ended_at' => DataClass::Internal,
            'deactivated_at' => DataClass::Internal,
            'restored_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'account_requests' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'status' => DataClass::Internal,
            'email' => DataClass::Personal,            // verschlüsselt, nur solange die Anfrage offen ist (RG5, RG6)
            'email_hash' => DataClass::Personal,       // Schlüssel-Hash der Adresse für die Eindeutigkeit
            'display_name' => DataClass::Personal,     // verschlüsselt, nur Selbstregistrierung und nur wenn nötig
            'role' => DataClass::Internal,
            'scopes' => DataClass::Internal,
            'token_hash' => DataClass::Internal,       // Hash des Links, nie der Link
            'requested_by_id' => DataClass::Internal,
            'decided_by_id' => DataClass::Internal,
            'decided_at' => DataClass::Internal,
            'privacy_notice_version' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'lock_version' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'access_states' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'security_version' => DataClass::Internal,
            'configuration_version' => DataClass::Internal,
            'synced_at' => DataClass::Internal,
            'gap_at' => DataClass::Internal,
            'purge_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
            'source' => DataClass::Internal,
            'released' => DataClass::Internal,
            'released_version' => DataClass::Internal,
        ],
        'auth_mode_changes' => [
            'id' => DataClass::Internal,
            'mode' => DataClass::Internal,
            'provider' => DataClass::Internal,
            'reason' => DataClass::Internal,
            'changed_at' => DataClass::Internal,
        ],
        'auth_local_holds' => [
            'id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'reason' => DataClass::Internal,
            'held_at' => DataClass::Internal,
            'released_at' => DataClass::Internal,
        ],
        'auth_passkey_enforcement_changes' => [
            'id' => DataClass::Internal,
            'stage' => DataClass::Internal,
            'reason' => DataClass::Internal,
            'changed_at' => DataClass::Internal,
        ],
        'auth_passkey_requirement_changes' => [
            'id' => DataClass::Internal,
            'stage' => DataClass::Internal,
            'reason' => DataClass::Internal,
            'changed_at' => DataClass::Internal,
        ],
        'auth_student_passkey_changes' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'group_id' => DataClass::Internal,
            'stage' => DataClass::Internal,
            'changed_at' => DataClass::Internal,
        ],
        'account_student_passkey_requests' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'number_hash' => DataClass::Internal,
            'token_hash' => DataClass::Internal,
            'attempts' => DataClass::Internal,
            'confirmed_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
        ],
        'account_student_passkey_resets' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'confirmed_by_id' => DataClass::Internal,
            'confirmed_at' => DataClass::Internal,
            'reported_at' => DataClass::Internal,
        ],
        'auth_student_password_groups' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'group_id' => DataClass::Internal,
            'enabled_at' => DataClass::Internal,
        ],
        'account_student_password_requests' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'number_hash' => DataClass::Internal,
            'token_hash' => DataClass::Internal,
            'attempts' => DataClass::Internal,
            'confirmed_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
        ],
        'account_student_password_resets' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'confirmed_by_id' => DataClass::Internal,
            'confirmed_at' => DataClass::Internal,
            'completed_at' => DataClass::Internal,
            'reported_at' => DataClass::Internal,
        ],
        'auth_passkeys' => [
            'id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'user_handle' => DataClass::Personal,     // zufällige Benutzerkennung je Konto, pseudonym (PK2)
            'credential_id' => DataClass::Personal,   // Kennung des Passkeys, pseudonym
            'public_key' => DataClass::Personal,      // öffentlicher Schlüssel, an die Person gebunden
            'sign_count' => DataClass::Internal,
            'transports' => DataClass::Internal,
            'backup_eligible' => DataClass::Internal,
            'label' => DataClass::Personal,           // Bezeichnung der Person; kurz, ohne Personendaten gedacht (PK4)
            'created_on' => DataClass::Internal,
            'last_used_on' => DataClass::Personal,    // Nutzungsverhalten, nur für die Inhaberin sichtbar (PK4)
        ],
        'auth_sign_in_marks' => [
            'id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'mark' => DataClass::Personal,             // HMAC je Konto oder Ländercode der Anmeldung (#385)
            'last_seen_month' => DataClass::Personal,  // Nutzungsverhalten, nur auf den Monat genau
        ],
        'federation_logout_marks' => [
            'id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'key_hash' => DataClass::Personal,     // HMAC von sid, sub oder jti: pseudonym, ohne App-Schlüssel nicht zuzuordnen (#415)
            'logged_out_at' => DataClass::Personal,
            'expires_at' => DataClass::Internal,
        ],
        'identity_link_blocks' => [
            'id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'issuer' => DataClass::Internal,
            'blocked_at' => DataClass::Internal,
            'released_until' => DataClass::Internal,
            'unclear_since' => DataClass::Internal,
            'triggered_by_ids' => DataClass::Personal,
            'involved_ids' => DataClass::Personal,
            'released_to_id' => DataClass::Internal,
        ],
        'identity_link_requests' => [
            'id' => DataClass::Internal,
            'issuer' => DataClass::Internal,
            'identity_key' => DataClass::Personal,   // HMAC wie bei identity_link_block_identities (#500)
            'code_key' => DataClass::Personal,       // HMAC des Codes, den die Person der Kontoverwaltung nennt
            'account_id' => DataClass::Internal,
            'target_id' => DataClass::Internal,
            'decision' => DataClass::Internal,
            'requested_at' => DataClass::Personal,
            'expires_at' => DataClass::Internal,
        ],
        'identity_link_block_identities' => [
            'id' => DataClass::Internal,
            'account_id' => DataClass::Internal,
            'issuer' => DataClass::Internal,
            'identity_key' => DataClass::Personal,   // HMAC: ohne App-Schlüssel nicht auf die Identität zurückzuführen (#497)
            'expires_at' => DataClass::Internal,
        ],
        'identity_profile_refreshes' => [
            'account_id' => DataClass::Internal,
            'marked_at' => DataClass::Internal,
            'attempts' => DataClass::Internal,
            'last_attempt_at' => DataClass::Internal,
            'name_origin' => DataClass::Internal,
            'email_origin' => DataClass::Internal,
            'address_changed_at' => DataClass::Internal,
        ],
        'identity_links' => [
            'id' => DataClass::Internal,
            'issuer' => DataClass::Internal,
            'subject' => DataClass::Personal,      // pseudonyme Kennung der Person beim Anbieter (Plan OIDC §2)
            'account_id' => DataClass::Internal,
            'tenant_id' => DataClass::Internal,
            'object_id' => DataClass::Personal,    // Objekt-ID der Person bei Entra
            'linked_at' => DataClass::Internal,
        ],
        'ident_reconciliation_marks' => [
            'id' => DataClass::Internal,
            'account_id' => DataClass::Personal,   // Verweis auf das Konto: zusammen mit dem Status personenbezogen (#310)
            'organization_id' => DataClass::Internal,
            'status' => DataClass::Personal,       // gesperrt bzw. ruhend und warum, je Person
            'state_id' => DataClass::Internal,
            'run_id' => DataClass::Internal,
            'first_seen_at' => DataClass::Internal,
            'recount' => DataClass::Internal,
            'confirmed_by_ids' => DataClass::Personal,   // Personen, die Schritt 2 freigegeben haben (VK14 d, #497)
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'ident_reconciliation_runs' => [
            'id' => DataClass::Internal,
            'started_at' => DataClass::Internal,
            'finished_at' => DataClass::Internal,
            'mandatory' => DataClass::Internal,
            'result' => DataClass::Internal,
            'reason' => DataClass::Internal,
            'state_id' => DataClass::Internal,
            'pairs' => DataClass::Internal,
            'active' => DataClass::Internal,
            'unassigned' => DataClass::Internal,
            'removed' => DataClass::Internal,
            'unknown' => DataClass::Internal,
            'new_unknown' => DataClass::Internal,
            'new_removed' => DataClass::Internal,
            'suspended' => DataClass::Internal,
            'released' => DataClass::Internal,
            'executed' => DataClass::Internal,
            'failed' => DataClass::Internal,
            'without_membership' => DataClass::Internal,
            'only_unknown' => DataClass::Internal,
            'declined' => DataClass::Internal,
            'declined_unknown' => DataClass::Internal,
            'held_counts' => DataClass::Internal,  // Zahlen je Organisation und Status, nie Konten (C5)
            'decision' => DataClass::Internal,
            'decided_at' => DataClass::Internal,
        ],
        'ident_reconciliation_settings' => [
            'id' => DataClass::Internal,
            'unknown_count' => DataClass::Internal,
            'unknown_percent' => DataClass::Internal,
            'removed_count' => DataClass::Internal,
            'removed_percent' => DataClass::Internal,
            'restore_pending_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'access_state_entries' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'entry_id' => DataClass::Personal,     // technische ID; bei einem Konto personenbezogen (gesperrt ja/nein)
            'effect' => DataClass::Internal,
            'security_version' => DataClass::Internal,
            'effective_at' => DataClass::Internal,
            'purge_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
            'kept_from' => DataClass::Personal,    // Kennung aus Ident, nur an der Kopie einer Sperre
            'source' => DataClass::Internal,
        ],
        'guest_accesses' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'purpose' => DataClass::Internal,
            'function_role' => DataClass::Internal,
            // Verweis auf eine Klasse oder ein einzelnes Kind (nur IDs) und Grundlage: bis zur Klärung der Einstufung wie
            // besonders schützenswert (docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md O11)
            'scopes' => DataClass::Sensitive,
            'basis' => DataClass::Sensitive,
            'link_channel' => DataClass::Internal,
            'token_hash' => DataClass::Secret,
            'single_use' => DataClass::Internal,
            'code_on_demand' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'revoked_at' => DataClass::Internal,
            'locked_at' => DataClass::Internal,
            'used_at' => DataClass::Internal,
            'last_used_at' => DataClass::Internal,
            'failed_attempts' => DataClass::Internal,
            'session_version' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'guest_access_codes' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'guest_access_id' => DataClass::Internal,
            'code_hash' => DataClass::Secret,
            'channel' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'reusable' => DataClass::Internal,
            'challenge_hash' => DataClass::Secret,
            'attempts' => DataClass::Internal,
            'consumed_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'guest_access_sessions' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'guest_access_id' => DataClass::Internal,
            'session_version' => DataClass::Internal,
            'started_at' => DataClass::Personal,   // Nutzung durch eine bestimmbare Person
            'last_seen_at' => DataClass::Personal,
            'expires_at' => DataClass::Internal,
            'ended_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'guest_access_steps' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'guest_access_id' => DataClass::Internal,
            'session_id' => DataClass::Internal,
            'code_hash' => DataClass::Secret,
            'channel' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'attempts' => DataClass::Internal,
            'consumed_at' => DataClass::Personal,   // Nutzung durch eine bestimmbare Person
            'confirmed_until' => DataClass::Personal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'guest_access_entries' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'guest_access_id' => DataClass::Internal,
            'batch_id' => DataClass::Internal,
            'abilities' => DataClass::Internal,
            'state' => DataClass::Internal,
            'requested_by_id' => DataClass::Personal,
            'requested_at' => DataClass::Internal,
            'decided_by_id' => DataClass::Personal,
            'decided_at' => DataClass::Internal,
            'ended_by_id' => DataClass::Personal,
            'ended_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'access_rest_register' => [
            'id' => DataClass::Internal,
            'position' => DataClass::Internal,
            'pending_at' => DataClass::Internal,
            'pending_reason' => DataClass::Internal,   // fester Code
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'countries' => [
            'id' => DataClass::Public,
            'iso_code' => DataClass::Public,
            'nationality_name' => DataClass::Public,
            'name' => DataClass::Public,
            'entry_source' => DataClass::Public,
            'is_active' => DataClass::Public,
            'valid_from' => DataClass::Public,
            'valid_until' => DataClass::Public,
            'successor_id' => DataClass::Public,
            'organization_id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'languages' => [
            'id' => DataClass::Public,
            'iso_code' => DataClass::Public,
            'name' => DataClass::Public,
            'entry_source' => DataClass::Public,
            'is_active' => DataClass::Public,
            'valid_from' => DataClass::Public,
            'valid_until' => DataClass::Public,
            'successor_id' => DataClass::Public,
            'organization_id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'cantons' => [
            'id' => DataClass::Public,
            'code' => DataClass::Public,
            'country_id' => DataClass::Public,
            'name' => DataClass::Public,
            'entry_source' => DataClass::Public,
            'is_active' => DataClass::Public,
            'valid_from' => DataClass::Public,
            'valid_until' => DataClass::Public,
            'successor_id' => DataClass::Public,
            'organization_id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'municipalities' => [
            'id' => DataClass::Public,
            'bfs_number' => DataClass::Public,
            'canton_id' => DataClass::Public,
            'name' => DataClass::Public,
            'entry_source' => DataClass::Public,
            'is_active' => DataClass::Public,
            'valid_from' => DataClass::Public,
            'valid_until' => DataClass::Public,
            'successor_id' => DataClass::Public,
            'organization_id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'localities' => [
            'id' => DataClass::Public,
            'code' => DataClass::Public,
            'postal_code' => DataClass::Public,
            'country_id' => DataClass::Public,
            'municipality_id' => DataClass::Public,
            'name' => DataClass::Public,
            'entry_source' => DataClass::Public,
            'is_active' => DataClass::Public,
            'valid_from' => DataClass::Public,
            'valid_until' => DataClass::Public,
            'successor_id' => DataClass::Public,
            'organization_id' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'reference_entry_states' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'list_key' => DataClass::Internal,
            'entry_id' => DataClass::Internal,
            'is_active' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'reference_releases' => [
            'id' => DataClass::Internal,
            'list_key' => DataClass::Internal,
            'source' => DataClass::Internal,
            'version' => DataClass::Internal,
            'published_on' => DataClass::Internal,
            'package_version' => DataClass::Internal,
            'package_hash' => DataClass::Internal,
            'report' => DataClass::Internal,
            'imported_at' => DataClass::Internal,
        ],
        'erasure_register_state' => [
            'id' => DataClass::Internal,
            'position' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'access_ident_transitions' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'ident_organization_id' => DataClass::Internal,
            'started_at' => DataClass::Internal,
            'ended_at' => DataClass::Internal,
            'returned_at' => DataClass::Internal,
            'reconciled_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
        ],
        'access_platform_assignments' => [   // wer welche Plattformrolle hat: personenbezogen, nur technische Referenzen
            'id' => DataClass::Internal,
            'actor' => DataClass::Internal,
            'subject' => DataClass::Personal,
            'role' => DataClass::Personal,
            'valid_from' => DataClass::Internal,
            'valid_until' => DataClass::Internal,
            'state' => DataClass::Internal,
            'reference' => DataClass::Internal,
            'requested_by_id' => DataClass::Personal,
            'decided_by_id' => DataClass::Personal,
            'decided_at' => DataClass::Internal,
            'ended_by_id' => DataClass::Personal,
            'ended_at' => DataClass::Internal,
            'reviewed_at' => DataClass::Internal,
            'review_reported_at' => DataClass::Internal,
            'tier' => DataClass::Internal,
            'sighted_at' => DataClass::Internal,
            'sighted_by_id' => DataClass::Personal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Personal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Personal,
            'resumed_at' => DataClass::Internal,
            'dormant_at' => DataClass::Internal,
            'dormant_reason' => DataClass::Internal,
        ],
        'access_platform_audit_requests' => [   // Auskunft zu zweit (RO16 PP6): Konto bis zur Bestätigung, höchstens 24 h
            'id' => DataClass::Internal,
            'account' => DataClass::Personal,
            'case_number' => DataClass::Internal,
            'requested_by' => DataClass::Personal,
            'created_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
        ],
        'access_closed_audit_requests' => [
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'kind' => DataClass::Internal,
            'account' => DataClass::Personal,
            'case_number' => DataClass::Internal,
            'requested_by' => DataClass::Personal,
            'created_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
        ],
        'security_closed_organizations' => [
            'organization_id' => DataClass::Internal,
            'instruction' => DataClass::Internal,
            'case_ref' => DataClass::Internal,
            'instructed_at' => DataClass::Internal,
            'closed_at' => DataClass::Internal,
            'settled_at' => DataClass::Internal,
        ],
        'access_role_proposals' => [   // Vorschlag aus einer bisherigen Rolle: personenbezogen, nur technische Referenzen
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'subject' => DataClass::Personal,
            'previous_role' => DataClass::Personal,
            'role' => DataClass::Personal,
            'state' => DataClass::Internal,
            'reference' => DataClass::Internal,
            'assignment_id' => DataClass::Internal,
            'decided_by_id' => DataClass::Personal,
            'decided_at' => DataClass::Internal,
            'expires_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Personal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Personal,
        ],
        'access_emergency_grants' => [   // Notfallzugriff eines Plattformkontos: personenbezogen, nur technische Referenzen
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'subject' => DataClass::Personal,
            'abilities' => DataClass::Internal,
            'cause' => DataClass::Internal,
            'reference' => DataClass::Internal,
            'started_at' => DataClass::Personal,
            'ends_at' => DataClass::Internal,
            'ended_at' => DataClass::Personal,
            'end_kind' => DataClass::Internal,
            'review_due_on' => DataClass::Internal,
            'reviewed_at' => DataClass::Internal,
            'reviewed_by_id' => DataClass::Personal,
            'review_result' => DataClass::Personal,
            'escalated_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Personal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Personal,
        ],
        'access_assignments' => [   // wer welche Rolle wo hat: personenbezogen, nur technische Referenzen
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'actor' => DataClass::Internal,
            'subject' => DataClass::Personal,
            'function_role' => DataClass::Personal,
            'module_roles' => DataClass::Internal,
            'scopes' => DataClass::Personal,
            'valid_from' => DataClass::Internal,
            'valid_until' => DataClass::Internal,
            'basis' => DataClass::Personal,
            'substitute_for' => DataClass::Personal,
            'delegated_from' => DataClass::Internal,
            'state' => DataClass::Personal,
            'sensitive' => DataClass::Internal,
            'requested_by_id' => DataClass::Personal,
            'decided_by_id' => DataClass::Personal,
            'decided_at' => DataClass::Internal,
            'ended_by_id' => DataClass::Personal,
            'ended_at' => DataClass::Internal,
            'reviewed_at' => DataClass::Internal,
            'review_reported_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Personal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Personal,
            'lock_version' => DataClass::Internal,
            'resumed_at' => DataClass::Internal,
            'dormant_at' => DataClass::Internal,
            'dormant_reason' => DataClass::Internal,
        ],
        'access_custom_roles' => [   // eigene Rollen der Schule: Konfiguration, personenbezogen nur die handelnden Konten
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'key' => DataClass::Internal,
            'parent' => DataClass::Internal,
            'name' => DataClass::Internal,
            'archived_at' => DataClass::Internal,
            'archived_by_id' => DataClass::Personal,
            'draft' => DataClass::Internal,
            'retired_at' => DataClass::Internal,
            'retired_by_id' => DataClass::Personal,
            'successor' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Personal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Personal,
            'lock_version' => DataClass::Internal,
        ],
        'access_manifest_releases' => [   // freigegebener Stand des Manifests: Konfiguration, personenbezogen nur die handelnden Konten
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'snapshot' => DataClass::Internal,
            'auto_release' => DataClass::Internal,
            'state' => DataClass::Internal,
            'requested_by_id' => DataClass::Personal,
            'decided_by_id' => DataClass::Personal,
            'decided_at' => DataClass::Internal,
            'reference' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Personal,
            'superseded_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Personal,
            'lock_version' => DataClass::Internal,
        ],
        'access_mappings' => [   // Versionen der Zuordnung: Konfiguration, personenbezogen nur die handelnden Konten
            'id' => DataClass::Internal,
            'organization_id' => DataClass::Internal,
            'version' => DataClass::Internal,
            'base_version' => DataClass::Internal,
            'content' => DataClass::Internal,
            'fingerprint' => DataClass::Internal,
            'manifest' => DataClass::Internal,
            'state' => DataClass::Internal,
            'needs_approval' => DataClass::Internal,
            'approved_by_id' => DataClass::Personal,
            'approved_at' => DataClass::Internal,
            'published_at' => DataClass::Internal,
            'created_at' => DataClass::Internal,
            'created_by_id' => DataClass::Personal,
            'superseded_at' => DataClass::Internal,
            'updated_at' => DataClass::Internal,
            'updated_by_id' => DataClass::Personal,
            'lock_version' => DataClass::Internal,
        ],
    ];

    /** @var array<string, array<string, DataClass>> */
    private static array $map = [];

    /**
     * Datenklassen festlegen bzw. ergänzen (spätere Aufrufe überschreiben einzelne Spalten).
     *
     * @param  array<string, array<string, DataClass|string>>  $map
     */
    public static function define(array $map): void
    {
        foreach ($map as $table => $columns) {
            foreach ($columns as $column => $class) {
                self::$map[$table][$column] = $class instanceof DataClass ? $class : DataClass::from($class);
            }
        }
    }

    /** Nur für Tests: zurück auf die Tabellen von Core. */
    public static function reset(): void
    {
        self::$map = [];
    }

    /** @return array<string, array<string, DataClass>> */
    public static function map(): array
    {
        $map = self::CORE;
        foreach (self::$map as $table => $columns) {
            $map[$table] = array_merge($map[$table] ?? [], $columns);
        }

        return $map;
    }

    /**
     * Höchste Stufe Kanton Zürich der Felder (KONZEPT-DATENSCHUTZ-ZH §2: je Modul gilt die höchste Stufe seiner
     * Felder; sie steht als `classification` im Steckbrief).
     *
     * @param  list<string>|null  $tables  nur diese Tabellen (null = alle mit Datenklassen)
     */
    public static function highestLevel(?array $tables = null): ZhLevel
    {
        $levels = [];
        foreach (self::map() as $table => $columns) {
            if ($tables !== null && ! in_array($table, $tables, true)) {
                continue;
            }
            foreach ($columns as $class) {
                $levels[] = $class->zhLevel();
            }
        }

        return ZhLevel::highest($levels);
    }

    public static function has(string $table, string $column): bool
    {
        return isset(self::$map[$table][$column]) || isset(self::CORE[$table][$column]);
    }

    public static function of(string $table, string $column): DataClass
    {
        return self::$map[$table][$column] ?? self::CORE[$table][$column] ?? DataClass::Personal;   // unbekannt: vorsichtig
    }

    /**
     * Änderungen nach Datenklasse (Historie): öffentlich/intern mit Werten, sonst nur «changed».
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array<string, array{old: mixed, new: mixed}|string>
     */
    public static function filterChanges(string $table, array $changes): array
    {
        $out = [];
        foreach ($changes as $column => $change) {
            $out[$column] = self::of($table, $column)->keepsValues() ? $change : 'changed';
        }

        return $out;
    }
}
