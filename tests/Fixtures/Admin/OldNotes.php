<?php

namespace EduKSX\Core\Tests\Fixtures\Admin;

use Carbon\CarbonImmutable;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Retention\RetentionCategory;
use EduKSX\Core\Retention\RetentionItem;

/** Erfundene Löschkategorie: [Tag der Frist, Person] je Organisation (#681). */
final class OldNotes extends RetentionCategory
{
    /** @var array<string, list<array{0: string, 1: string|null}>> */
    public static array $due = [];

    public function key(): string
    {
        return 'old_notes';
    }

    public function label(): string
    {
        return 'Alte Notizen';
    }

    public function deadline(): string
    {
        return '1 Jahr';
    }

    public function resource(): ?string
    {
        return null;
    }

    public function due(CarbonImmutable $asOf): iterable
    {
        $organization = (string) OrganizationContext::current();
        foreach (self::$due[$organization] ?? [] as $i => [$day, $person]) {
            if ($day <= $asOf->toDateString()) {
                yield new RetentionItem((string) $i, $day, $organization, $person);
            }
        }
    }

    public function stillDue(RetentionItem $item, CarbonImmutable $asOf): bool
    {
        return true;
    }

    public function delete(RetentionItem $item): bool
    {
        return false;
    }
}
