<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Events\IdentReconciliationFailed;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Bestandsabgleich mit Ident (KONZEPT-BESTANDSABGLEICH, #310): Lauf, Stand und Entscheide des Betriebs. Ausgaben nennen
 * nie ein Subjekt oder eine Konto-ID, nur Zahlen und Organisationen (BA11, BA16).
 *
 *     php artisan eduksx:bestandsabgleich                       # Lauf jetzt
 *     php artisan eduksx:bestandsabgleich --falls-faellig       # Zeitplan (alle 15 Minuten)
 *     php artisan eduksx:bestandsabgleich --status              # Stand, gehaltene Läufe je Organisation
 *     php artisan eduksx:bestandsabgleich --freigeben --lauf=<ID> <Nachweis>
 *     php artisan eduksx:bestandsabgleich --verwerfen --lauf=<ID> <Nachweis>
 *     php artisan eduksx:bestandsabgleich --vermerke-aufheben <Nachweis>   # nach dem Ausschalten
 *     php artisan eduksx:bestandsabgleich --schwelle=unknown_count=4 <Nachweis>
 *
 * `<Nachweis>`: Entscheide treffen zwei Personen (Rollenkonzept F136 i, #617). Beide geben dasselbe ein, `--person=<UUID>` für jede der beiden,
 * `--grund="…"` und `--auftrag=<Nummer>`, dazu das eigene `--kuerzel`; die zweite führt mit `--bestaetigen` aus.
 *
 * @internal
 */
final class IdentReconciliationCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:bestandsabgleich
        {--falls-faellig : nur laufen, wenn ein Lauf fällig ist (Zeitplan)}
        {--status : Stand zeigen, nichts ändern}
        {--freigeben : gehaltene Läufe freigeben (Notbremse), danach Lauf}
        {--verwerfen : gehaltene Läufe verwerfen; Sperren bleiben, Paare zählen neu, danach Lauf}
        {--lauf= : Kennung des jüngsten gehaltenen Laufs aus --status (Freigeben, Verwerfen)}
        {--vermerke-aufheben : alle Vermerke aufheben, wenn der Abgleich dauerhaft ausgeschaltet ist}
        {--schwelle=* : Schwelle der Notbremse ändern, z. B. unknown_count=4 (höchstens das Vierfache)}
        {--person=* : UUID der Konten beider handelnden Personen im Betrieb, zweimal angeben}
        {--grund= : Grund, Pflicht bei Entscheiden (ohne Namen von Personen)}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Bestand der Konten aus Ident abgleichen (verpasste Löschungen und Entzüge nachholen)';

    public function handle(): int
    {
        if ($this->option('status')) {
            return $this->status();
        }
        if ($this->option('falls-faellig') && ! IdentReconciliation::due()) {
            return self::SUCCESS;
        }
        try {
            $decision = array_values(array_filter(['freigeben', 'verwerfen', 'vermerke-aufheben', 'schwelle'], fn (string $name): bool => (bool) $this->option($name)));
            if ($decision !== []) {
                $done = false;
                $status = $this->decide($decision, $done);
                if ($status !== self::SUCCESS || ! $done || ! in_array($decision[0], ['freigeben', 'verwerfen'], true) || ! IdentReconciliation::enabled()) {
                    return $status;
                }
            }
            $result = IdentReconciliation::run();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        } catch (IdentReconciliationFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(sprintf('Lauf %s: %s%s; %d Paare, %d gesperrt bzw. ruhend, %d aufgehoben, %d ausgeführt, %d Fehler.',
            $result['id'], $result['result'], $result['reason'] !== null ? " ({$result['reason']})" : '', $result['pairs'], $result['suspended'], $result['released'], $result['executed'], $result['failed']));
        if ($result['held']) {
            $this->warn('Notbremse hält Schritt 2 zurück: --status zeigt die Zahlen je Organisation.');
        }

        return $result['result'] === 'failed' || $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param  non-empty-list<string>  $decision */
    private function decide(array $decision, bool &$done): int
    {
        if (count($decision) > 1) {
            throw new InvalidArgumentException('Nur ein Entscheid je Aufruf.');
        }
        $people = array_values(array_unique(array_map(fn (mixed $id): string => is_string($id) ? strtolower(trim($id)) : '', (array) $this->option('person'))));
        sort($people);
        [$run, $reason, $values] = [strtolower($this->text('lauf')), trim($this->text('grund')), $this->thresholds()];
        IdentReconciliation::assertDecision($people, $reason);
        IdentReconciliation::assertThresholds($values);
        $step = ['freigeben' => 'release', 'verwerfen' => 'discard', 'vermerke-aufheben' => 'release_marks', 'schwelle' => 'thresholds'][$decision[0]] ?? '';

        return $this->proven('accounts', $step, function () use ($step, $people, $run, $reason, $values, &$done): int {
            $this->line(match ($step) {
                'release' => IdentReconciliation::release($run, $people, $reason).' Lauf/Läufe entschieden.',
                'discard' => IdentReconciliation::discard($run, $people, $reason).' Lauf/Läufe entschieden.',
                'release_marks' => IdentReconciliation::releaseAll($people, $reason).' Vermerk(e) aufgehoben.',
                default => (function () use ($values, $people, $reason): string {
                    IdentReconciliation::setThresholds($values, $people, $reason);

                    return 'Schwellen geändert.';
                })(),
            });
            $done = true;

            return self::SUCCESS;
        }, scope: [$run, $reason, (string) json_encode($values), ...$people], two: true);
    }

    /** @return array<string, mixed> */
    private function thresholds(): array
    {
        $values = [];
        $pairs = $this->option('schwelle');
        foreach (is_array($pairs) ? $pairs : [] as $pair) {
            [$key, $value] = array_pad(explode('=', is_string($pair) ? $pair : '', 2), 2, '');
            $values[$key] = is_numeric($value) ? $value + 0 : $value;
        }
        ksort($values);

        return $values;
    }

    private function text(string $name): string
    {
        $value = $this->option($name);

        return is_string($value) ? $value : '';
    }

    private function status(): int
    {
        $wrong = IdentReconciliation::misconfiguration();
        if ($wrong !== null) {
            $this->error($wrong);

            return self::FAILURE;
        }
        if (! IdentReconciliation::enabled()) {
            $this->line('Bestandsabgleich nicht eingeschaltet.');

            return self::SUCCESS;
        }
        $last = IdentReconciliation::lastSuccess();
        $this->line('Letzter erfolgreicher Lauf: '.($last?->toDateTimeString() ?? 'noch keiner').' UTC');
        $this->line('Start täglich: '.sprintf('%02d:%02d', 1 + intdiv(IdentReconciliation::slotMinutes(), 60), IdentReconciliation::slotMinutes() % 60).(config('eduksx.ident_reconciliation.hourly') ? ' (stündlich eingestellt)' : ''));
        $counts = IdentReconciliation::counts();
        $this->line("Vermerke: unknown {$counts['unknown']}, removed {$counts['removed']}, unassigned {$counts['unassigned']}; davon unbestätigt {$counts['unconfirmed']}; Konten ohne Zugehörigkeit {$counts['without_membership']}");
        $unresolved = IdentReconciliation::unresolved();
        if ($unresolved > 0) {
            $this->warn('Seit mehr als '.IdentReconciliation::unresolvedDays()." Tagen ungeklärt gesperrt: {$unresolved}. Mit der Schule klären und je Fall entscheiden.");
        }
        $exceptions = IdentReconciliation::exceptions();
        if ($exceptions['only_unknown'] > 0) {
            $this->line("Konten, für die ein Austritt nicht zählt: {$exceptions['only_unknown']}. Das Modul beendet diese Zugehörigkeiten selbst.");
        }
        if ($exceptions['declined'] > 0) {
            $this->warn("Vom Modul absichtlich nicht gesperrt: {$exceptions['declined']}. Mit der Schule klären; bis dahin bleibt der Zugang offen.");
        }
        if ($exceptions['declined_unknown'] > 0) {
            $this->warn("Davon in Ident nicht mehr vorhanden: {$exceptions['declined_unknown']} (letztes Konto der Verwaltung). Die Schule setzt einen Ersatz ein.");
        }
        $t = IdentReconciliation::thresholds();
        $this->line("Notbremse: unknown > {$t['unknown_count']} und > {$t['unknown_percent']} %, removed/unassigned > {$t['removed_count']} und > {$t['removed_percent']} %");
        if (IdentReconciliation::restorePending()) {
            $this->warn('Pflichtlauf nach dem Zurückspielen offen: Anmeldung über Ident gesperrt.');
        }
        foreach (IdentReconciliation::holds() as $hold) {
            $this->warn("Gehalten: Lauf {$hold['id']} vom {$hold['started_at']} UTC");
            $rows = [];
            foreach ($hold['counts'] as $organizationId => $byStatus) {
                $rows[] = [$organizationId === IdentReconciliation::ACCOUNT_SCOPE ? 'alle (ohne Organisation)' : $organizationId, $byStatus['unknown'] ?? 0, $byStatus['removed'] ?? 0, $byStatus['unassigned'] ?? 0];
            }
            $this->table(['Organisation', 'unknown', 'removed', 'unassigned'], $rows);
        }

        return self::SUCCESS;
    }
}
