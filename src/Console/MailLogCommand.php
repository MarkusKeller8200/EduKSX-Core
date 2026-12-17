<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Mail\MailLog;
use Illuminate\Console\Command;

/**
 * Mail-Protokoll: Einträge älter als die Frist (Vorgabe 90 Tage) löschen (#53).
 *
 * @internal
 */
final class MailLogCommand extends Command
{
    protected $signature = 'eduksx:mailprotokoll {--prune : Einträge älter als die Frist löschen}';

    protected $description = 'Mail-Protokoll (ohne Inhalt) nach Frist aufräumen';

    public function handle(): int
    {
        if (! MailLog::installed()) {
            $this->warn('Tabelle fehlt: php artisan vendor:publish --tag=eduksx-mail-migrations');

            return self::SUCCESS;
        }
        if ($this->option('prune')) {
            $this->line(MailLog::prune().' Eintrag/Einträge gelöscht.');

            return self::SUCCESS;
        }
        $this->line('Frist: '.(int) config('eduksx.mail_log.retention_days', 90).' Tage. Mit --prune aufräumen.');

        return self::SUCCESS;
    }
}
