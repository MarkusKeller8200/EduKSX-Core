<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Konten mit mehreren Verknüpfungen zum selben Anbieter finden und nach der Klärung einzeln lösen (KONZEPT-ANMELDUNG §4a,
 * VK8; #453). Nennt nur interne IDs, nie die Kennung der Identität. Wählt nie selbst eine Verknüpfung aus.
 * Lösen und Klären brauchen Auftrag und zwei Personen (Rollenkonzept F136 i, #617).
 *
 * @internal
 */
final class IdentityLinksCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:verknuepfungen-pruefen
        {--loesen= : ID der Verknüpfung, die nicht gilt}
        {--geklaert= : ID eines Kontos, dessen verbliebene Verknüpfung nach der Klärung gilt}
        {--anbieter= : mit --geklaert, wenn das Konto bei mehreren Anbietern ruht}
        {--sitzungen-beendet : alle Sitzungen des Kontos sind bereits von Hand beendet}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Konten mit mehreren Verknüpfungen zum selben Anbieter anzeigen und nach der Klärung lösen';

    public function handle(): int
    {
        if (! Schema::hasTable(Federation::TABLE)) {
            $this->warn('Tabelle fehlt: php artisan vendor:publish --tag=eduksx-federation-migrations');

            return self::SUCCESS;
        }
        $link = is_string($this->option('loesen')) ? $this->option('loesen') : '';
        $account = is_string($this->option('geklaert')) ? $this->option('geklaert') : '';
        if ($link !== '' || $account !== '') {
            $this->line('Zuerst mit der Person klären, welche Verknüpfung gilt.');
            $done = false;
            $status = $link !== '' ? $this->unlink($link, $done) : $this->clarify($account, $done);
            if ($status !== self::SUCCESS || ! $done) {
                return $status;
            }
        }
        $accounts = LinkManagement::allAmbiguous();
        if ($accounts === []) {
            $this->info('Kein Konto hat mehrere oder ungeklärte Verknüpfungen mit demselben Anbieter.');

            return self::SUCCESS;
        }
        $this->warn(count($accounts).' Konto/Konten mit mehreren oder ungeklärten Verknüpfungen; ihre Anmeldung über den Anbieter ruht:');
        foreach ($accounts as $account) {
            $this->line('Konto '.$account['account_id'].' ('.($account['provider'] ?? 'Anbieter nicht mehr eingerichtet').')');
            foreach ($account['links'] as $entry) {
                $this->line('  Verknüpfung '.$entry['id'].' vom '.$entry['linked_at']);
            }
        }

        return self::FAILURE;
    }

    private function unlink(string $link, bool &$done): int
    {
        $row = Str::isUuid($link) ? DB::table(Federation::TABLE)->where('id', strtolower($link))->first(['account_id']) : null;
        $ended = (bool) $this->option('sitzungen-beendet');

        return $this->proven('accounts', 'unlink', function () use ($link, $ended, &$done): int {
            try {
                $done = LinkManagement::clear($link, $ended);
            } catch (FederationFailed $e) {
                $this->error($e->reason === 'not_configured'
                    ? 'Nichts gelöst: Weder Core noch Modul kann die Sitzungen dieses Kontos beenden. Zuerst alle Sitzungen und «Angemeldet bleiben» des Kontos im Modul beenden, dann mit --sitzungen-beendet neu beantragen.'
                    : 'Nichts gelöst ('.$e->reason.').');

                return self::FAILURE;
            }
            if (! $done) {
                $this->error('Keine Verknüpfung eines ruhenden Kontos: nichts gelöst.');

                return self::FAILURE;
            }
            $this->info('Verknüpfung gelöst.');

            return self::SUCCESS;
        }, account: $row !== null ? (string) $row->account_id : null, scope: [strtolower($link), $ended ? 'sessions_ended' : ''], two: true);
    }

    private function clarify(string $account, bool &$done): int
    {
        $provider = is_string($this->option('anbieter')) ? $this->option('anbieter') : null;

        return $this->proven('accounts', 'clarify_link', function () use ($account, $provider, &$done): int {
            $done = LinkManagement::clarifyOnServer($account, $provider);
            if (! $done) {
                $this->error('Nichts vermerkt: Das Konto ruht nicht, hat noch mehrere Verknüpfungen oder ruht bei mehreren Anbietern (--anbieter angeben).');

                return self::FAILURE;
            }
            $this->info('Konto geklärt. Hat die Löschung beim Anbieter das Konto gesperrt, hebt die Kontoverwaltung die Sperre im Modul auf.');

            return self::SUCCESS;
        }, account: $account, scope: [(string) $provider], two: true);
    }
}
