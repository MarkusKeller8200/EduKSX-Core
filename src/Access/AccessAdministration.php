<?php

namespace EduKSX\Core\Access;

/**
 * Rechte der Rechteverwaltung und ihre Vorlage (docs/KONZEPT-ROLLEN.md «Rechte der Rechteverwaltung», E27; Etappe 2b,
 * #156): welche Funktionsrolle ab Werk welches `access.*`-Recht hat. Die Schule passt die Vorlage wie jede Zuordnung
 * an, sobald Zuordnungen anpassbar sind (Etappe 2c); bis dahin gilt sie fest.
 *
 *     AccessAdministration::rights('org_admin');                                  // ['access.roles.read', …]
 *     AccessAdministration::grants('board.president', 'access.approvals.approve');   // true
 *
 * Keine dieser Rollen erhält dadurch Fachrechte (R6). Es zählt der genaue Rollenschlüssel: Eigene Rollen der Schule
 * und Unterrollen erben die Rechte der Rechteverwaltung nicht.
 *
 * @experimental
 */
final class AccessAdministration
{
    public const ROLES_READ = 'access.roles.read';

    public const ROLES_CREATE = 'access.roles.create';

    public const ROLES_UPDATE = 'access.roles.update';

    public const ROLES_ARCHIVE = 'access.roles.archive';

    public const ROLES_SUSPEND = 'access.roles.suspend';

    public const ASSIGNMENTS_READ = 'access.assignments.read';

    public const ASSIGNMENTS_CREATE = 'access.assignments.create';

    public const ASSIGNMENTS_REVOKE = 'access.assignments.revoke';

    public const ASSIGNMENTS_SUSPEND = 'access.assignments.suspend';

    public const MAPPINGS_READ = 'access.mappings.read';

    public const MAPPINGS_UPDATE = 'access.mappings.update';

    public const APPROVALS_REVIEW = 'access.approvals.review';

    public const APPROVALS_APPROVE = 'access.approvals.approve';

    public const DELEGATIONS_MANAGE = 'access.delegations.manage';

    public const REVIEWS_MANAGE = 'access.reviews.manage';

    public const MATRIX_EXPORT = 'access.matrix.export';

    public const INSPECTOR_USE = 'access.inspector.use';

    public const AUDIT_READ = 'access.audit.read';

    /** Export des Sicherheitsprotokolls: eigenes Recht, getrennt vom Ansehen (Entscheid 18.12.2026, E75). */
    public const AUDIT_EXPORT = 'access.audit.export';

    /** Halt im Sicherheitsprotokoll setzen, verlängern, aufheben: eigenes Recht, mit zweiter Person (Entscheid 18.12.2026, E76). */
    public const AUDIT_HOLD = 'access.audit.hold';

    /** Sichtung eines Notfallzugriffs des Plattformbetriebs: Kontrolle, nie zusammen mit Vergabe (E42, E47, F90; #316). */
    public const EMERGENCY_REVIEW = 'access.emergency.review';

    /** Alle Rechte der Rechteverwaltung, in der Reihenfolge des Konzepts. */
    public const RIGHTS = [
        self::ROLES_READ, self::ROLES_CREATE, self::ROLES_UPDATE, self::ROLES_ARCHIVE, self::ROLES_SUSPEND,
        self::ASSIGNMENTS_READ, self::ASSIGNMENTS_CREATE, self::ASSIGNMENTS_REVOKE, self::ASSIGNMENTS_SUSPEND,
        self::MAPPINGS_READ, self::MAPPINGS_UPDATE, self::APPROVALS_REVIEW, self::APPROVALS_APPROVE,
        self::DELEGATIONS_MANAGE, self::REVIEWS_MANAGE, self::MATRIX_EXPORT, self::INSPECTOR_USE, self::AUDIT_READ,
        self::AUDIT_EXPORT, self::AUDIT_HOLD, self::EMERGENCY_REVIEW,
    ];

    /** Servicekonten verwaltet die Systemadministration (E36), nicht der Organisations-Admin. */
    public const SERVICE_ACCOUNT_MANAGER = 'ict.system_admin';

    /** Ein Servicekonto gibt die ADV frei (E36). */
    public const SERVICE_ACCOUNT_APPROVER = 'governance.data_owner';

    private const CONTROL = [
        self::ROLES_READ, self::ASSIGNMENTS_READ, self::MAPPINGS_READ, self::MATRIX_EXPORT, self::INSPECTOR_USE, self::AUDIT_READ,
    ];

    /** Vorlage (E27): Funktionsrolle → Rechte der Rechteverwaltung. */
    private const TEMPLATE = [
        'org_admin' => [
            self::ROLES_READ, self::ROLES_CREATE, self::ROLES_UPDATE, self::ROLES_ARCHIVE, self::ROLES_SUSPEND,
            self::ASSIGNMENTS_READ, self::ASSIGNMENTS_CREATE, self::ASSIGNMENTS_REVOKE, self::ASSIGNMENTS_SUSPEND,
            self::MAPPINGS_READ, self::APPROVALS_REVIEW, self::APPROVALS_APPROVE, self::DELEGATIONS_MANAGE,
            self::REVIEWS_MANAGE, self::MATRIX_EXPORT, self::INSPECTOR_USE,
        ],
        'governance.data_owner' => [
            self::MAPPINGS_READ, self::MAPPINGS_UPDATE, self::ASSIGNMENTS_READ, self::APPROVALS_REVIEW, self::APPROVALS_APPROVE,
            self::MATRIX_EXPORT,
        ],
        'ict.application_manager' => [self::MAPPINGS_READ, self::MAPPINGS_UPDATE, self::MATRIX_EXPORT, self::INSPECTOR_USE],
        'governance.data_protection_officer' => [...self::CONTROL, self::AUDIT_EXPORT, self::AUDIT_HOLD, self::EMERGENCY_REVIEW],
        'governance.security_officer' => [...self::CONTROL, self::AUDIT_EXPORT, self::AUDIT_HOLD, self::EMERGENCY_REVIEW, self::ROLES_SUSPEND, self::ASSIGNMENTS_SUSPEND],
        'governance.auditor' => [self::ROLES_READ, self::ASSIGNMENTS_READ, self::MAPPINGS_READ, self::MATRIX_EXPORT, self::AUDIT_READ],
        'board.president' => [self::APPROVALS_REVIEW, self::APPROVALS_APPROVE],
    ];

    /**
     * Rechte der Rechteverwaltung, die diese Funktionsrolle ab Werk hat; leer für jede andere Rolle.
     *
     * @return list<string>
     */
    public static function rights(string $functionRole): array
    {
        return self::TEMPLATE[$functionRole] ?? [];
    }

    /** Hat die Funktionsrolle dieses Recht ab Werk? */
    public static function grants(string $functionRole, string $right): bool
    {
        return in_array($right, self::rights($functionRole), true);
    }

    /**
     * Funktionsrollen der Vorlage.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        return array_keys(self::TEMPLATE);
    }
}
