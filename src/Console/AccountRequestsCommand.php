<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Accounts\AccountProvisioning;
use EduKSX\Core\Accounts\AccountRequests;
use Illuminate\Console\Command;

/**
 * Einladung und Registrierung (#354, RG6): verfallene Anfragen abschliessen, abgeschlossene Zeilen nach der Frist
 * löschen. Stündlich im Zeitplan von Core, sobald die Tabelle besteht.
 *
 * @internal
 */
final class AccountRequestsCommand extends Command
{
    protected $signature = 'eduksx:kontoanfragen {--prune : abgeschlossene Anfragen älter als die Frist (30 Tage) löschen}';

    protected $description = 'Einladungen und Registrierungen verfallen lassen und aufräumen';

    public function handle(): int
    {
        if (! AccountRequests::installed()) {
            $this->line('Registrierung nicht eingerichtet (Tabelle fehlt).');

            return self::SUCCESS;
        }
        if (app()->bound(AccountProvisioning::class)) {
            $this->line(app(AccountRequests::class)->expireOverdue().' Anfrage(n) verfallen.');
        }
        if ($this->option('prune')) {
            $this->line(AccountRequests::prune().' Anfrage(n) gelöscht.');
        }

        return self::SUCCESS;
    }
}
