<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Accounts\AllSessions;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\LocalExit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Anmeldemodus anzeigen, Übergangsfrist begleiten und im Notfall zurück auf `local` (KONZEPT-ANMELDUNG §2; Core #189).
 * Umschalten auf `federated`/`mixed` geht nur in der Oberfläche mit Probeanmeldung, nie hier. Ausgabe nur Anzahl, interne
 * IDs nur mit `--ids` (Auflage 12). Zurück auf `local` braucht Auftrag und zwei Personen (Rollenkonzept F136 i, #617).
 *
 * Module, die den Rückweg von Ident je Organisation nicht gehen können, behalten hier ihren Notausgang (AU4, #645): `--auftrag` ist
 * dann der schriftliche Entscheid der verantwortlichen Stelle, dazu kommt die Feststellung des Betriebs. Danach sind Konten gesperrt,
 * bis `--freigeben` jedes einzeln nennt; `--auftrag` ist dann der Abgleich oder die Bestätigung der Stelle.
 *
 * @internal
 */
final class AuthModeCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:anmeldemodus
        {modus? : nur «local» (Notfall auf dem Server)}
        {--konto= : interne ID des Kontos, das zurückschaltet}
        {--ids : interne IDs nicht verknüpfter bzw. gesperrter Konten ausgeben}
        {--feststellung= : Notausgang ohne Rückweg: Geschäftsnummer der schriftlichen Feststellung des Betriebs, dass Ident dauerhaft ausfällt}
        {--ausfall-seit= : Beginn des Ausfalls, JJJJ-MM-TT; mindestens 5 Arbeitstage zurück}
        {--eingestellt : Ident wird endgültig eingestellt; statt --ausfall-seit}
        {--freigeben=* : interne ID eines nach dem Notausgang gesperrten Kontos, je Konto einmal angeben}
        {--verknuepfung-loesen : mit --freigeben: Die Identität ist geprüft (ZF11), die Verknüpfung mit Ident gleich lösen}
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
            $this->line((AuthMode::prune() + LocalExit::prune()).' Eintrag/Einträge gelöscht.');

            return self::SUCCESS;
        }
        if ($this->option('erinnern')) {
            $this->line(AuthMode::remindIfDue() ? 'Erinnerung ausgelöst.' : 'Keine Erinnerung fällig.');

            return self::SUCCESS;
        }
        $release = array_values(array_unique(array_filter((array) $this->option('freigeben'), fn (mixed $id): bool => is_string($id) && $id !== '')));
        if ($release !== []) {
            return $this->release($release);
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

        $held = LocalExit::held();
        if ($held !== []) {
            $this->line('Nach dem Notausgang gesperrte Konten: '.count($held));
            foreach ($this->option('ids') ? $held : [] as $id) {
                $this->line($id);
            }
        }

        return self::SUCCESS;
    }

    /** @param  list<string>  $ids */
    private function release(array $ids): int
    {
        sort($ids);

        $unlink = $this->option('verknuepfung-loesen') === true;
        $known = fn (): array => $unlink ? [...LocalExit::held(), ...LocalExit::releasedAccounts()] : LocalExit::held();   // Lösen geht auch nachträglich

        return $this->proven('accounts', $unlink ? 'mode_local_release_unlink' : 'mode_local_release', function () use ($ids, $unlink): int {
            try {
                $unlinked = DB::transaction(function () use ($ids, $unlink): int {
                    $reference = $this->proofText('auftrag');
                    if (AuthMode::releaseHeld(array_values(array_intersect($ids, LocalExit::held())), $reference) !== []) {
                        throw FederationFailed::because('unlink_refused');   // inzwischen anderswo freigegeben
                    }

                    return $unlink ? array_sum(array_map(fn (string $id): int => LinkManagement::clearReleased($id, $reference), $ids)) : 0;
                });
            } catch (FederationFailed $e) {
                $this->error('Nichts geändert: '.($e->reason === 'unlink_no_other_login' ? 'Mindestens ein Konto hätte danach keinen Anmeldeweg. Zuerst im Modul ein Passwort setzen.' : 'Der Stand hat sich geändert, bitte wiederholen.'));

                return self::FAILURE;
            }
            $this->info('Freigegeben: '.count($ids).'. '.($unlink ? "Gelöste Verknüpfungen: {$unlinked}." : 'Verknüpfte Konten melden sich erst an, wenn die Kontoverwaltung nach Prüfung der Identität die Verknüpfung löst.'));

            return self::SUCCESS;
        }, scope: $ids, two: true, check: fn (): array => array_diff($ids, $known()) === [] ? [] : ['Mindestens eines dieser Konten ist nicht gesperrt (Liste: --ids).']);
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

        $exits = AuthMode::localRefusal() === 'exit_on_server';
        $since = $this->option('eingestellt') ? null : $this->proofText('ausfall-seit');
        $exit = $exits ? ['reference' => $this->proofText('auftrag'), 'finding' => $this->proofText('feststellung'), 'since' => $since] : null;

        return $this->proven('accounts', 'mode_local', function () use ($account, $exit): int {
            try {
                $held = AuthMode::switchToLocalByCommand($account, $exit);
            } catch (AuthModeRefused $e) {
                $this->error('Abgewiesen: '.$e->reason.($e->reason === 'organization_led' ? '. EduKSX-Ident führt mindestens eine Organisation. Bei einem dauerhaften Ausfall gilt je Organisation eduksx:ident-rueckweg (AU4).' : ''));

                return self::FAILURE;
            }
            $this->info('Modus: local');
            if ($held !== null) {
                $this->afterExit($held);
            }

            return self::SUCCESS;
        }, account: $account, scope: $exit === null ? [] : [$exit['finding'], (string) $since], two: true, check: fn (): array => $exit === null ? [] : $this->exitProblems($exit));
    }

    /**
     * @param  array{reference: string, finding: string, since: string|null}  $exit
     * @return list<string>
     */
    private function exitProblems(array $exit): array
    {
        $problems = [];
        if (! LocalExit::installed()) {
            $problems[] = 'Die Tabelle für die Sperren fehlt (php artisan vendor:publish --tag=eduksx-federation-migrations, dann migrate).';
        }
        if (preg_match(PlatformAssignments::REFERENCE_PATTERN, $exit['finding']) !== 1 || $exit['finding'] === $exit['reference']) {
            $problems[] = '--feststellung: Geschäftsnummer der schriftlichen Feststellung des Betriebs, eine andere als der Entscheid der verantwortlichen Stelle (--auftrag). '.PlatformAssignments::REFERENCE_HINT;
        }
        if ($exit['since'] === null ? $this->proofText('ausfall-seit') !== '' : ! LocalExit::lasting($exit['since'])) {
            $problems[] = 'Entweder --eingestellt oder --ausfall-seit angeben: Datum als JJJJ-MM-TT, mindestens '.LocalExit::WORKING_DAYS.' Arbeitstage zurück. Vorher ist ein Ausfall nicht dauerhaft (AU4). Feiertage zählt der Betrieb selbst nicht mit.';
        }

        return $problems;
    }

    /** Wer gesperrt ist, darf auch nicht angemeldet bleiben. */
    private function afterExit(int $held): void
    {
        $this->line("Gesperrte Konten: {$held}. Offen sind nur Notfallkonten und rein lokale Konten mit Grundrechten.");
        if (in_array(null, array_column(AllSessions::end(), 'count'), true)) {
            $this->error('Nicht alle Sitzungen sind beendet: eduksx:sitzungen-beenden --ausfuehren wiederholen.');
        }
        $this->line('Weiter so:');
        $this->line('1. Konten mit der führenden Quelle abgleichen oder einzeln durch die verantwortliche Stelle bestätigen lassen, dann freigeben: eduksx:anmeldemodus --freigeben=<ID> --auftrag=…, zu zweit. Die verantwortliche Stelle gibt ihr eigenes Konto nicht selbst frei.');
        $this->line('2. Die Kontoverwaltung prüft die Identität und löst die Verknüpfung. Für das erste Konto der Kontoverwaltung geht das hier, mit --freigeben und --verknuepfung-loesen. Neue Rechte vergibt immer eine andere Person.');
        $this->line('3. Kommt Ident zurück: in der Oberfläche umschalten, mit Probeanmeldung (MX19).');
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
