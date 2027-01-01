<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Events\EventOutbox;
use Illuminate\Console\Command;

/**
 * Ausgehende Ereignisse zustellen (#591). Die Ausgabe nennt nur Anzahlen.
 *
 * @internal
 */
final class SendEventsCommand extends Command
{
    protected $signature = 'eduksx:ereignisse-senden
        {--stand : nur zeigen, wie viele warten oder aufgegeben sind}
        {--erneut : aufgegebene Ereignisse noch einmal zustellen}
        {--prune : zugestellte und aufgegebene nach der Frist löschen}';

    protected $description = 'Ausgehende Ereignisse an andere Module zustellen';

    public function handle(): int
    {
        if (! EventOutbox::installed()) {
            $this->error('Die Tabelle fehlt: vendor:publish --tag=eduksx-outbox-migrations und migrieren.');

            return self::FAILURE;
        }
        if ($this->option('prune') === true) {
            $this->info('Gelöscht: '.EventOutbox::prune());

            return self::SUCCESS;
        }
        if ($this->option('stand') === true) {
            $status = EventOutbox::status();
            $this->info("Wartend: {$status['waiting']} (ältestes seit {$status['oldest_minutes']} Minuten), aufgegeben: {$status['failed']}");

            return self::SUCCESS;
        }
        if ($this->option('erneut') === true) {
            $this->info('Wieder geöffnet: '.EventOutbox::reopen());
        }
        $result = EventOutbox::deliver();
        $this->info("Zugestellt: {$result['delivered']}, später noch einmal: {$result['retried']}, aufgegeben: {$result['failed']}");

        return self::SUCCESS;
    }
}
