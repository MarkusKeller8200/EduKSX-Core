<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Archive\ArchiveOffer;
use EduKSX\Core\Archive\ArchiveOffers;
use Illuminate\Console\Command;

/**
 * Archivangebote: offene auflisten und ohne Antwort erinnern (DB-Standard B3, DB-E20). Löscht nie.
 *
 * @internal
 */
final class ArchiveOffersCommand extends Command
{
    protected $signature = 'eduksx:archivangebote
        {--list : offene Angebote anzeigen, nichts ändern}';

    protected $description = 'Archivangebote ohne Antwort erinnern (anbieten, dann löschen)';

    public function handle(ArchiveOffers $offers): int
    {
        if ($this->option('list')) {
            $rows = ArchiveOffer::query()->where('status', 'offered')->orderBy('offered_at')->get()
                ->map(fn (ArchiveOffer $o): array => [$o->id, $o->kind, count($o->subject_ids), $o->offered_at->toDateString(), $o->reminder_count]);
            $this->table(['ID', 'Art', 'Anzahl', 'Angeboten', 'Erinnerungen'], $rows->all());

            return self::SUCCESS;
        }
        $count = $offers->remindDue();
        $this->info("{$count} Archivangebot(e) erinnert.");

        return self::SUCCESS;
    }
}
