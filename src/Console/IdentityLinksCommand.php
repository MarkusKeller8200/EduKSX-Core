<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Federation\Federation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Konten mit mehreren Verknüpfungen zum selben Anbieter finden und nach der Klärung einzeln lösen (KONZEPT-ANMELDUNG §4a,
 * VK8; #453). Nennt nur interne IDs, nie die Kennung der Identität. Wählt nie selbst eine Verknüpfung aus.
 *
 * @internal
 */
final class IdentityLinksCommand extends Command
{
    protected $signature = 'eduksx:verknuepfungen-pruefen
        {--loesen= : ID der Verknüpfung, die nicht gilt}
        {--bestaetigt : mit --loesen wirklich lösen}';

    protected $description = 'Konten mit mehreren Verknüpfungen zum selben Anbieter anzeigen und nach der Klärung lösen';

    public function handle(): int
    {
        if (! Schema::hasTable(Federation::TABLE)) {
            $this->warn('Tabelle fehlt: php artisan vendor:publish --tag=eduksx-federation-migrations');

            return self::SUCCESS;
        }
        $link = $this->option('loesen');
        if (is_string($link) && $link !== '') {
            if (! $this->option('bestaetigt')) {
                $this->warn('Probelauf. Zuerst mit der Person klären, welche Verknüpfung gilt, dann mit --bestaetigt lösen.');

                return self::SUCCESS;
            }
            if (! LinkManagement::clear($link)) {
                $this->error('Keine von mehreren Verknüpfungen eines Kontos: nichts gelöst.');

                return self::FAILURE;
            }
            $this->info('Verknüpfung gelöst.');
        }
        $accounts = LinkManagement::ambiguous();
        if ($accounts === []) {
            $this->info('Kein Konto hat mehrere Verknüpfungen mit demselben Anbieter.');

            return self::SUCCESS;
        }
        $this->warn(count($accounts).' Konto/Konten mit mehreren Verknüpfungen; ihre Anmeldung über den Anbieter ruht:');
        foreach ($accounts as $account) {
            $this->line('Konto '.$account['account_id'].' ('.($account['provider'] ?? 'Anbieter nicht mehr eingerichtet').')');
            foreach ($account['links'] as $entry) {
                $this->line('  Verknüpfung '.$entry['id'].' vom '.$entry['linked_at']);
            }
        }

        return self::FAILURE;
    }
}
