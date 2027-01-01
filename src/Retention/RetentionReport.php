<?php

namespace EduKSX\Core\Retention;

/**
 * Ergebnis eines Löschlaufs oder einer Vorschau (#595): nur Anzahlen. Was wartet, steht nur als Summe, nicht je Art: Eine einzelne
 * eingeschränkte Bearbeitung liesse sonst auf die Person schliessen.
 *
 * @experimental
 */
final readonly class RetentionReport
{
    /**
     * @param  list<array{category: string, label: string, deadline: string, active: bool, count: int, soon: int}>  $rows  `count`: gelöscht bzw. jetzt fällig;
     *                                                                                                                     `soon`: nur in der Vorschau, in den nächsten Tagen fällig
     * @param  int  $waiting  zurückgestellt wegen einer Sperre oder einer Einschränkung
     * @param  int  $failed  nicht gelöscht wegen eines Fehlers; der nächste Lauf versucht es wieder
     */
    public function __construct(public array $rows, public int $waiting, public int $failed) {}

    public function total(): int
    {
        return array_sum(array_map(fn (array $row): int => $row['active'] ? $row['count'] : 0, $this->rows));
    }

    /** @return array{rows: list<array{category: string, label: string, deadline: string, active: bool, count: int, soon: int}>, total: int, waiting: int, failed: int} */
    public function toArray(): array
    {
        return ['rows' => $this->rows, 'total' => $this->total(), 'waiting' => $this->waiting, 'failed' => $this->failed];
    }
}
