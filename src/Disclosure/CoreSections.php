<?php

namespace EduKSX\Core\Disclosure;

use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Abschnitte aus den Tabellen des Core (#658) und die begründeten Ausnahmen. Eine neue Tabelle mit Personenbezug gehört hierher; der Test
 * `CoreSectionsTest` schlägt sonst fehl. Das Sicherheitsprotokoll liefert `SecurityLogReader` ({@see PersonalData}).
 *
 * @internal
 */
final class CoreSections
{
    private const TECHNICAL = 'nur technisch';

    private const CHECK_VALUE = 'Prüfwert, nur technisch';

    private const OTHERS = 'nennt andere Personen';

    private const ACTING = 'nennt nur, wer gehandelt hat; die eigenen Schritte stehen im Sicherheitsprotokoll';

    /** @return array<string, DisclosureSection> */
    public static function all(): array
    {
        $sections = [
            new DisclosureSection('passkeys', 'Passkeys', 'auth_passkeys', ['account_id'],
                fields: ['label', 'transports', 'backup_eligible', 'created_on'],
                personOnly: ['last_used_on'],   // PK4
                omitted: ['user_handle' => self::TECHNICAL, 'credential_id' => self::TECHNICAL, 'public_key' => self::TECHNICAL, 'sign_count' => self::TECHNICAL],
                checked: ['label', 'transports'], accountWide: true),
            new DisclosureSection('passkey_links', 'Offene Links zum Einrichten eines Passkeys', 'account_passkey_links', ['account_id'],
                fields: ['organization_id', 'purpose', 'created_at', 'expires_at'],
                omitted: ['token_hash' => self::CHECK_VALUE, 'attempts' => self::TECHNICAL]),
            new DisclosureSection('passkey_states', 'Ausnahmen von der Passkey-Pflicht', 'account_passkey_states', ['account_id'],
                fields: ['organization_id', 'exception_until', 'exception_by_id', 'exception_ended_at', 'deactivated_at', 'restored_at', 'created_at', 'updated_at']),
            new DisclosureSection('student_passkey_requests', 'Anfragen für einen Passkey', 'account_student_passkey_requests', ['account_id'],
                fields: ['organization_id', 'kind', 'confirmed_at', 'created_at', 'expires_at'],
                omitted: ['number_hash' => self::CHECK_VALUE, 'token_hash' => self::CHECK_VALUE, 'attempts' => self::TECHNICAL]),
            new DisclosureSection('student_passkey_resets', 'Bestätigungen für einen Passkey', 'account_student_passkey_resets', ['account_id'],
                fields: ['organization_id', 'kind', 'confirmed_by_id', 'confirmed_at', 'reported_at']),
            new DisclosureSection('student_password_requests', 'Anfragen für ein neues Passwort', 'account_student_password_requests', ['account_id'],
                fields: ['organization_id', 'confirmed_at', 'created_at', 'expires_at'],
                omitted: ['number_hash' => self::CHECK_VALUE, 'token_hash' => self::CHECK_VALUE, 'attempts' => self::TECHNICAL]),
            new DisclosureSection('student_password_resets', 'Freigaben für ein neues Passwort', 'account_student_password_resets', ['account_id'],
                fields: ['organization_id', 'confirmed_by_id', 'confirmed_at', 'completed_at', 'reported_at']),
            // ob eine zweite Person nötig war und ob Zurückgehaltenes herausging, verriete eine Sperre zum Schutz anderer (B2b AS2)
            new DisclosureSection('disclosure_requests', 'Gesuche um Auskunft', 'disclosure_requests', ['account_id'],
                fields: ['organization_id', 'case_reference', 'identity_check', 'status', 'requested_by_id', 'handover', 'created_at'],
                concealed: ['updated_at' => 'kann auf eine Freigabe hinweisen', 'expires_at' => 'kann auf eine Freigabe hinweisen', 'decision' => 'kann auf zurückgehaltene Angaben hinweisen', 'confirmed_by_id' => 'kann auf zurückgehaltene Angaben hinweisen'],
                map: fn (array $row): array => ['status' => $row['status'] === 'pending' ? 'ready' : $row['status']] + $row),
            new DisclosureSection('factor_resets', 'Zurücksetzen des zweiten Faktors', 'account_factor_resets', ['account_id'],
                fields: ['organization_id', 'status', 'requested_by_id', 'confirmed_by_id', 'reset_at', 'created_at', 'updated_at', 'expires_at'],
                omitted: ['token_hash' => self::CHECK_VALUE, 'code_hash' => self::CHECK_VALUE, 'attempts' => self::TECHNICAL]),
            new DisclosureSection('sign_in_environments', 'Bekannte Umgebungen der Anmeldung', 'auth_sign_in_marks', ['account_id'],
                personOnly: ['kind', 'mark', 'last_seen_month'], accountWide: true,
                map: fn (array $row): array => $row['kind'] === 'country' ? $row : array_diff_key($row, ['mark' => true])),   // beim Browser nur ein Prüfwert
            new DisclosureSection('local_holds', 'Sperre nach dem Wechsel der Anmeldung', 'auth_local_holds', ['account_id'],
                fields: ['reason', 'held_at', 'released_at'], accountWide: true),
            new DisclosureSection('identities', 'Verknüpfte Anmeldungen', 'identity_links',
                fields: ['linked_at'],
                personOnly: ['issuer', 'subject', 'tenant_id', 'object_id'],   // der Anbieter verriete der einen Schule die andere
                omitted: ['account_id' => 'steht oben in der Auskunft'],
                checked: ['tenant_id', 'object_id'], accountWide: true,
                // solange offen ist, wem das Konto gehört, kann die Identität die einer anderen Person sein (VK11)
                select: fn (Builder $q, DisclosureSubject $who): mixed => $who->ambiguous ? $q->whereRaw('1 = 0') : $q->whereIn('account_id', $who->ids())),
            new DisclosureSection('identity_profile', 'Herkunft von Name und Adresse', 'identity_profile_refreshes', ['account_id'],
                fields: ['name_origin', 'email_origin', 'marked_at', 'attempts', 'last_attempt_at', 'address_changed_at'], accountWide: true),
            new DisclosureSection('identity_blocks', 'Gesperrte Verknüpfungen', 'identity_link_blocks', ['account_id'],
                fields: ['blocked_at', 'released_until', 'unclear_since'], personOnly: ['issuer'], accountWide: true,
                omitted: ['triggered_by_ids' => self::OTHERS, 'involved_ids' => self::OTHERS],
                concealed: ['released_to_id' => 'Dass es ein anderes Konto gibt, erfährt die Person nicht (VK4 d).']),
            new DisclosureSection('identity_block_identities', 'Gelöste Anmeldungen', 'identity_link_block_identities', ['account_id'],
                fields: ['expires_at'], personOnly: ['issuer'], accountWide: true, omitted: ['identity_key' => self::CHECK_VALUE]),
            new DisclosureSection('identity_requests', 'Anfragen zur Verknüpfung', 'identity_link_requests', ['account_id'],
                fields: ['requested_at', 'expires_at'], personOnly: ['issuer'], accountWide: true,
                omitted: ['decision' => 'Auskunft dazu gibt die Kontoverwaltung', 'identity_key' => self::CHECK_VALUE, 'code_key' => self::CHECK_VALUE],
                concealed: ['target_id' => 'Dass es ein anderes Konto gibt, erfährt die Person nicht (VK4 d).']),
            new DisclosureSection('identity_consents', 'Zustimmung zur Verknüpfung mit diesem Konto', 'identity_link_requests', ['target_id'],
                fields: ['decision', 'requested_at', 'expires_at'], personOnly: ['issuer'], accountWide: true,
                omitted: ['identity_key' => self::CHECK_VALUE, 'code_key' => self::CHECK_VALUE],
                concealed: ['account_id' => 'wie oben, für das bisherige Konto']),
            new DisclosureSection('reconciliation_marks', 'Vermerke aus dem Abgleich mit EduKSX-Ident', 'ident_reconciliation_marks', ['account_id'],
                fields: ['organization_id', 'status', 'first_seen_at', 'created_at', 'updated_at'],
                omitted: ['state_id' => self::TECHNICAL, 'run_id' => self::TECHNICAL, 'recount' => self::TECHNICAL, 'confirmed_by_ids' => self::OTHERS]),
            new DisclosureSection('account_locks', 'Sperren des Kontos', 'access_state_entries',
                fields: ['organization_id', 'effect', 'effective_at', 'source', 'created_at', 'updated_at'],
                omitted: ['kind' => 'hier immer das Konto', 'entry_id' => 'steht oben in der Auskunft', 'security_version' => self::TECHNICAL, 'purge_at' => self::TECHNICAL, 'kept_from' => self::TECHNICAL],
                select: fn (Builder $q, DisclosureSubject $who): mixed => $q->where('kind', 'account')->whereIn('entry_id', $who->ids())),
            new DisclosureSection('role_assignments', 'Zugewiesene Rollen', 'access_assignments',
                fields: ['organization_id', 'function_role', 'module_roles', 'scopes', 'valid_from', 'valid_until', 'basis', 'substitute_for', 'state', 'sensitive', 'requested_by_id', 'decided_by_id', 'decided_at',
                    'ended_by_id', 'ended_at', 'reviewed_at', 'resumed_at', 'dormant_at', 'dormant_reason', 'created_at', 'updated_at'],
                omitted: ['actor' => 'hier immer eine Person', 'subject' => 'steht oben in der Auskunft', 'delegated_from' => self::TECHNICAL, 'review_reported_at' => self::TECHNICAL,
                    'created_by_id' => self::TECHNICAL, 'updated_by_id' => self::TECHNICAL],
                others: ['substitute_for'],
                map: self::withoutChildren(...),
                select: fn (Builder $q, DisclosureSubject $who): mixed => $q->where('actor', Assignment::PERSON)->whereIn('subject', $who->ids())),
            new DisclosureSection('platform_roles', 'Plattformrollen', 'access_platform_assignments',
                fields: ['role', 'state', 'valid_from', 'valid_until', 'reference', 'tier', 'decided_at', 'reviewed_at', 'sighted_at', 'ended_at', 'resumed_at', 'dormant_at', 'dormant_reason', 'created_at', 'updated_at'],
                omitted: ['actor' => 'hier immer eine Person', 'subject' => 'steht oben in der Auskunft', 'review_reported_at' => self::TECHNICAL,
                    ...array_fill_keys(['requested_by_id', 'decided_by_id', 'ended_by_id', 'sighted_by_id', 'created_by_id', 'updated_by_id'], self::OTHERS)],   // RO16 PP9
                platform: true,
                select: fn (Builder $q, DisclosureSubject $who): mixed => $q->where('actor', Assignment::PERSON)->whereIn('subject', $who->ids())),
            new DisclosureSection('role_proposals', 'Vorschläge aus bisherigen Rollen', 'access_role_proposals', ['subject'],
                fields: ['organization_id', 'role', 'previous_role', 'state', 'reference', 'created_at', 'expires_at', 'decided_at', 'updated_at'],
                omitted: ['assignment_id' => self::TECHNICAL, ...array_fill_keys(['decided_by_id', 'created_by_id', 'updated_by_id'], self::OTHERS)]),
            new DisclosureSection('role_requests', 'Anträge auf eine Rolle', 'role_requests', ['target_user_id'],
                fields: ['organization_id', 'requested_role', 'previous_role', 'mandate_reference', 'reason', 'status', 'requested_by_id', 'decided_by_id', 'decided_at', 'created_at', 'updated_at', 'expires_at']),
            new DisclosureSection('emergency_grants', 'Notfallzugriffe dieses Kontos', 'access_emergency_grants', ['subject'],
                fields: ['organization_id', 'abilities', 'cause', 'reference', 'started_at', 'ends_at', 'ended_at', 'end_kind', 'review_due_on', 'reviewed_at', 'reviewed_by_id', 'review_result', 'escalated_at', 'created_at', 'updated_at'],
                omitted: ['created_by_id' => self::TECHNICAL, 'updated_by_id' => self::TECHNICAL],
                checked: ['abilities']),
            new DisclosureSection('service_accounts', 'Servicekonten mit Verantwortung oder Stellvertretung', 'service_accounts', ['responsible_user_id', 'deputy_user_id'],
                fields: ['organization_id', 'name', 'purpose', 'status', 'scopes', 'created_at'],
                checked: ['scopes'],
                omitted: [...array_fill_keys(['responsible_lost_at', 'responsible_locked_since', 'responsible_lock_ended_at', 'rests_since', 'updated_at'], 'kann die andere verantwortliche Person betreffen')],
                concealed: ['responsible_proposed_id' => 'Wer vorgeschlagen ist, erfahren die Verantwortlichen nicht (P47).', 'responsible_proposed_at' => 'wie oben', 'responsible_proposed_as_deputy' => 'wie oben']),
            new DisclosureSection('service_account_proposals', 'Vorschläge als verantwortliche Person eines Servicekontos', 'service_accounts', ['responsible_proposed_id'],
                fields: ['organization_id', 'name', 'purpose', 'responsible_proposed_at', 'responsible_proposed_as_deputy']),
            new DisclosureSection('service_account_steps', 'Eigene Schritte an Servicekonten', 'service_account_audit', ['actor_id'],
                fields: ['organization_id', 'action', 'created_at'],
                omitted: ['event_id' => self::TECHNICAL, 'service_account_id' => self::TECHNICAL, 'token_id' => self::TECHNICAL, 'actor_label' => 'eigener Anzeigename zur Zeit des Schritts',
                    'details' => 'kann andere Personen nennen', 'result' => 'verriete bei einem Vorschlag, ob es zu einer Adresse ein Konto gibt']),
            new DisclosureSection('changes', 'Eigene Änderungen an Daten', (string) config('eduksx.history.table', 'data_changes'), ['actor_id'],
                fields: ['organization_id', 'subject_type', 'action', 'source', 'occurred_at'],
                omitted: ['subject_id' => 'kann eine andere Person bezeichnen', 'changes' => 'kann andere Personen nennen', 'actor_type' => self::TECHNICAL, 'actor_label' => 'eigener Anzeigename zur Zeit der Änderung',
                    'event_id' => self::TECHNICAL, 'transaction_id' => self::TECHNICAL, 'request_id' => self::TECHNICAL, 'schema_version' => self::TECHNICAL]),
            new DisclosureSection('changes_about', 'Änderungen am eigenen Konto', (string) config('eduksx.history.table', 'data_changes'),
                fields: ['organization_id', 'subject_type', 'action', 'changes', 'source', 'actor_id', 'occurred_at'],
                omitted: ['subject_id' => 'steht oben in der Auskunft', 'actor_type' => self::TECHNICAL, 'actor_label' => self::OTHERS,
                    'event_id' => self::TECHNICAL, 'transaction_id' => self::TECHNICAL, 'request_id' => self::TECHNICAL, 'schema_version' => self::TECHNICAL],
                terms: ['changes' => 'Geänderte Felder'],
                // nur UUID: Eine Zahl als Kennung träfe auch andere Arten von Datensätzen
                select: fn (Builder $q, DisclosureSubject $who): mixed => $q->whereIn('subject_id', array_values(array_filter($who->ids(), Str::isUuid(...)))),
                map: fn (array $row): array => ['changes' => array_keys((array) json_decode((string) $row['changes'], true))] + $row),   // die Werte können andere Personen nennen
        ];

        return array_combine(array_map(fn (DisclosureSection $section): string => $section->key, $sections), $sections);
    }

    /**
     * Bereiche, die ein einzelnes Kind meinen, zeigt der Core nie mit Wert ({@see ScopeTypes::HIDDEN}).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function withoutChildren(array $row): array
    {
        $scopes = json_decode((string) $row['scopes'], true);
        foreach (is_array($scopes) ? array_keys($scopes) : [] as $type) {
            if (in_array($type, ScopeTypes::HIDDEN, true)) {
                $scopes[$type] = '*';
            }
        }

        return ['scopes' => $scopes] + $row;
    }

    /** @return array<string, array{reason: string, named: bool}> */
    public static function exempt(): array
    {
        $named = [
            (string) config('eduksx.mail.table', 'mail_connections') => 'Postfächer der Organisation, kein Konto einer Person',
            'mail_log' => 'Empfänger nur mit maskierter Adresse; lässt sich keinem Konto sicher zuordnen',
            'account_requests' => 'gehört noch zu keinem Konto; Adresse und Name verschwinden mit dem Abschluss',
            'idempotency_keys' => 'Antworten auf Anfragen an die Schnittstelle, verschlüsselt und ohne Namen des Kontos, 24 Stunden; die Daten selbst stehen in ihren Tabellen',
            'event_outbox' => 'Kopien für andere Module, nur Kennungen, höchstens 90 Tage',
            'federation_logout_marks' => 'nur Prüfwerte, 24 Stunden',
            ...array_fill_keys([
                'settings', (string) config('eduksx.archive_offers.table', 'archive_offers'), 'access_custom_roles', 'access_manifest_releases', 'access_mappings',
                'access_platform_cutover_marks', 'guest_access_entries',
            ], self::ACTING),
            ...array_fill_keys(['guest_accesses', 'guest_access_sessions', 'guest_access_steps', 'guest_access_codes'], 'Zugänge ohne Konto; Auskunft gibt die Schule, die sie ausgestellt hat'),
        ];
        // Schon der Hinweis auf diese Vorgänge verriete etwas: laufende Abklärungen und Einschränkungen, auch zum Schutz anderer (B2b AS2).
        $unnamed = [
            ...array_fill_keys(['security_holds', 'security_hold_requests', 'processing_restrictions', 'processing_restriction_graces'], 'Halte und eingeschränkte Bearbeitung nennen Vorgang und handelnde Personen; die eigene Einschränkung meldet das Modul mit dem Datensatz (AS1).'),
            ...array_fill_keys(['command_requests', 'access_platform_audit_requests', 'access_closed_audit_requests'], 'offener Vorgang zwischen zwei Personen des Betriebs, höchstens 7 Tage; das Ergebnis steht im Sicherheitsprotokoll'),
            SecurityLog::table() => 'eigener Abschnitt über SecurityLogReader',
        ];

        return [
            ...array_map(fn (string $reason): array => ['reason' => $reason, 'named' => true], $named),
            ...array_map(fn (string $reason): array => ['reason' => $reason, 'named' => false], $unnamed),
        ];
    }
}
