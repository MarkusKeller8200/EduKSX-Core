<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use Illuminate\Console\Command;

/**
 * Anmeldemodus anzeigen, Übergangsfrist begleiten und im Notfall zurück auf `local` (KONZEPT-ANMELDUNG §2; Core #189).
 * Umschalten auf `federated`/`mixed` geht nur in der Oberfläche mit Probeanmeldung, nie hier. Ausgabe nur Anzahl, interne
 * IDs nur mit `--ids` (Auflage 12). Zurück auf `local` braucht Auftrag und zwei Personen (Rollenkonzept F136 i, #617).
 *
 * @internal
 */
final class AuthModeCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:anmeldemodus
        {modus? : nur «local» (Notfall auf dem Server)}
        {--konto= : interne ID des Kontos, das zurückschaltet}
        {--ids : interne IDs nicht verknüpfter Konten ausgeben}
        {--deaktivieren : nach Fristende nicht verknüpfte Konten ermitteln (Probelauf)}
        {--bestaetigt : mit --deaktivieren wirklich deaktivieren}
        {--erinnern : 7 Tage vor Fristende das Modul anstossen (Zeitplan)}
        {--prune : Einträge älter als ein Jahr löschen, laufender Modus bleibt}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Anmeldemodus (local, federated, mixed): Stand, Übergangsfrist, Notfall zurück auf local';

    public function handle(): int
    {
        if (! AuthMode::installed()) {
            $this->warn('Tabelle fehlt: php artisan vendor:publish --tag=eduksx-federation-migrations');

            return self::SUCCESS;
        }
        if ($this->option('prune')) {
            $this->line(AuthMode::prune().' Eintrag/Einträge gelöscht.');

            return self::SUCCESS;
        }
        if ($this->option('erinnern')) {
            $this->line(AuthMode::remindIfDue() ? 'Erinnerung ausgelöst.' : 'Keine Erinnerung fällig.');

            return self::SUCCESS;
        }
        $mode = $this->argument('modus');
        if (is_string($mode) && $mode !== '') {
            return $this->switchBack($mode);
        }
        if ($this->option('deaktivieren')) {
            return $this->deactivate();
        }
        $this->line('Modus: '.AuthMode::current());
        $since = AuthMode::since();
        if ($since !== null) {
            $end = AuthMode::graceEndsAt();
            $this->line('Seit: '.$since->toDateString().', Übergangsfrist bis: '.$end?->toDateString());
            $unlinked = AuthMode::unlinked();
            $this->line('Nicht verknüpfte Konten: '.count($unlinked));
            if ($this->option('ids')) {
                foreach ($unlinked as $id) {
                    $this->line($id);
                }
            }
        }

        return self::SUCCESS;
    }

    private function switchBack(string $mode): int
    {
        $account = $this->option('konto');
        if ($mode !== 'local') {
            $this->error('Auf dem Server nur zurück auf «local»; Umschalten auf den Anbieter in der Oberfläche mit Probeanmeldung.');

            return self::FAILURE;
        }
        if (! is_string($account) || $account === '') {
            $this->error('--konto=<interne ID> angeben.');

            return self::FAILURE;
        }
        if (AuthMode::current() === 'local') {
            $this->info('Modus: local');

            return self::SUCCESS;
        }

        return $this->proven('accounts', 'mode_local', function () use ($account): int {
            try {
                AuthMode::switchToLocalByCommand($account);
            } catch (AuthModeRefused $e) {
                $this->error('Abgewiesen: '.$e->reason.($e->reason === 'organization_led' ? '. EduKSX-Ident führt mindestens eine Organisation. Bei einem dauerhaften Ausfall gilt je Organisation eduksx:ident-rueckweg (AU4).' : ''));

                return self::FAILURE;
            }
            $this->info('Modus: local');

            return self::SUCCESS;
        }, account: $account, two: true);
    }

    private function deactivate(): int
    {
        if (AuthMode::current() === 'local' || AuthMode::inGrace()) {
            $this->warn('Nichts zu tun: Modus local oder Übergangsfrist läuft noch.');

            return self::SUCCESS;
        }
        $confirmed = (bool) $this->option('bestaetigt');
        $ids = AuthMode::deactivateUnlinked($confirmed);
        $this->line(($confirmed ? 'Deaktiviert: ' : 'Probelauf, würde deaktivieren: ').count($ids));
        if ($this->option('ids')) {
            foreach ($ids as $id) {
                $this->line($id);
            }
        }
        if (! $confirmed && $ids !== []) {
            $this->line('Mit --bestaetigt ausführen.');
        }

        return self::SUCCESS;
    }
}
