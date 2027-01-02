<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\RoleRequestAccounts;
use EduKSX\Core\Access\RoleRequests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Vier-Augen-Vergabe (#49): überfällige Anträge verfallen lassen, entschiedene nach Frist löschen.
 *
 * @internal
 */
final class RoleRequestsCommand extends Command
{
    protected $signature = 'eduksx:rollenantraege {--prune : entschiedene Anträge nach der Frist löschen (1 Jahr, verfallene 30 Tage)}';

    protected $description = 'Rollenanträge (Vier-Augen-Vergabe) verfallen lassen und aufräumen';

    public function handle(): int
    {
        if (RoleRequests::roles() === [] || ! Schema::hasTable((string) config('eduksx.role_requests.table', 'role_requests'))) {
            $this->line('Vier-Augen-Vergabe nicht eingeschaltet.');

            return self::SUCCESS;
        }
        if (app()->bound(RoleRequestAccounts::class)) {
            $this->line(app(RoleRequests::class)->expireOverdue().' Antrag/Anträge verfallen.');
        }
        if ($this->option('prune')) {
            $this->line(RoleRequests::prune().' Antrag/Anträge gelöscht.');
        }

        return self::SUCCESS;
    }
}
