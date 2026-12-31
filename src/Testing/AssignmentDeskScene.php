<?php

namespace EduKSX\Core\Testing;

use Closure;
use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\AssignmentDesk;

/**
 * Ausgangslage für {@see AssertsAssignmentDesk}, nur mit erfundenen Konten: Eine Schule mit genau zwei Admin-Personen,
 * eine zweite Schule mit eigener Admin-Person und ein Konto ohne Rolle.
 *
 * @experimental
 */
final readonly class AssignmentDeskScene
{
    /**
     * @param  AccessActor  $admin  Admin-Person der Schule
     * @param  AccessActor  $second  Zweite Admin-Person derselben Schule; mehr gibt es nicht
     * @param  AccessActor  $foreign  Admin-Person der anderen Schule
     * @param  AccessActor  $bystander  Konto der Schule ohne Recht der Rechteverwaltung
     * @param  string  $account  Konto der Schule ohne Rolle
     * @param  string  $role  Rolle, die sich ohne zweite Person vergeben lässt
     * @param  string  $sensitiveRole  Rolle, die eine zweite Person braucht
     * @param  Closure(): array{ok: int, denied: int, steps: int}  $views  Anzahl Einträge im Sicherheitsprotokoll: gelungene und abgewiesene Einsichten, vollzogene Schritte
     * @param  string  $adminRole  Rolle der Admin-Person
     * @param  array{account: string, value: string}|null  $pupil  Konto mit einer Zuweisung zu einem einzelnen Kind und dessen Kennung; null nur, wenn die Umsetzung solche Zuweisungen nicht kennt
     */
    public function __construct(
        public AssignmentDesk $desk,
        public AccessActor $admin,
        public AccessActor $second,
        public AccessActor $foreign,
        public AccessActor $bystander,
        public string $account,
        public string $role,
        public string $sensitiveRole,
        public Closure $views,
        public string $adminRole = 'org_admin',
        public ?array $pupil = null,
    ) {}
}
