<?php

namespace EduKSX\Core\Testing;

use Closure;
use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\ReviewDesk;

/**
 * Ausgangslage für {@see AssertsReviewDesk}, nur mit erfundenen Konten: ein laufender Durchgang, in dem mindestens die
 * Rollen von `$admin` und `$account` noch zu bestätigen sind.
 *
 * @experimental
 */
final readonly class ReviewDeskScene
{
    /**
     * @param  AccessActor  $admin  Admin-Person der Schule; ihre eigene Rolle ist auch zu bestätigen
     * @param  AccessActor  $second  Zweite Person derselben Schule, die bestätigen darf
     * @param  AccessActor  $foreign  Admin-Person einer anderen Schule
     * @param  AccessActor  $bystander  Konto der Schule ohne Recht der Rechteverwaltung
     * @param  string  $account  Konto mit genau einer Rolle, die zu bestätigen ist
     * @param  Closure(): array{ok: int, denied: int, steps: int}  $views  Anzahl Einträge im Sicherheitsprotokoll: gelungene und abgewiesene Einsichten, vollzogene Schritte
     * @param  Closure(): void  $change  Ändert den fälligen Eintrag von `$account`, ohne ihn zu bestätigen, etwa durch Sperren
     * @param  array{account: string, value: string}|null  $pupil  Konto mit einer fälligen Zuweisung zu einem einzelnen Kind und dessen Kennung; null nur, wenn die Umsetzung solche nicht kennt
     */
    public function __construct(
        public ReviewDesk $desk,
        public AccessActor $admin,
        public AccessActor $second,
        public AccessActor $foreign,
        public AccessActor $bystander,
        public string $account,
        public Closure $views,
        public Closure $change,
        public ?array $pupil = null,
    ) {}
}
