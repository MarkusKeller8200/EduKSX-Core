<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Access\AuditSuccession;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\ClosedAudits;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Spreadsheet\SpreadsheetWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Protokoll einer Schule vor und nach der Löschung ihrer Organisation (#437, KONZEPT-ROLLEN §8g AI8): Weisung festhalten, Organisation
 * schliessen, herausgeben oder löschen. Jeder Schritt braucht den schriftlichen Auftrag und zwei Personen; ohne Schritt nur der Stand.
 *
 * @internal
 */
final class SchoolAuditCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:schulprotokoll
        {organisation : ID der Organisation}
        {schritt? : weisung-herausgabe, weisung-loeschen, schliessen, herausgeben oder loeschen}
        {--ordner= : Ziel für «herausgeben», ein bestehender, leerer Ordner}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Protokoll einer Schule bei ihrer Löschung: Weisung, schliessen, herausgeben, löschen';

    public function handle(): int
    {
        $organization = $this->argument('organisation');
        $id = is_string($organization) ? strtolower($organization) : '';
        $step = $this->argument('schritt');
        if (! Str::isUuid($id)) {
            $this->error('Es braucht die ID der Organisation.');

            return self::FAILURE;
        }
        if ($step === null) {
            return $this->show($id);
        }
        $status = ClosedAudits::status($id);
        $instruction = $status['instruction'] ?? null;
        $closed = $status !== null && $status['closed'];
        $check = match ($step) {
            'weisung-herausgabe', 'weisung-loeschen' => fn (): array => ClosedAudits::instructionProblems($id),
            'schliessen' => fn (): array => $closed ? ['Das Protokoll ist schon geschlossen.'] : ($instruction === null
                ? ['Zuerst die Weisung der Schule festhalten (weisung-herausgabe oder weisung-loeschen).'] : ClosedAudits::problems($id)),
            'herausgeben' => fn (): array => $instruction !== ClosedAudits::HANDOVER || ! $closed
                ? ['Dafür braucht es die Weisung «weisung-herausgabe», und die Organisation ist gelöscht bzw. geschlossen.'] : [...ClosedAudits::problems($id), ...$this->folderProblems()],
            'loeschen' => fn (): array => $instruction !== ClosedAudits::DELETE || ! $closed
                ? ['Dafür braucht es die Weisung «weisung-loeschen», und die Organisation ist gelöscht bzw. geschlossen.'] : ClosedAudits::problems($id),
            default => null,
        };
        if ($check === null) {
            $this->error('Unbekannter Schritt.');

            return self::FAILURE;
        }

        return $this->proven('access', 'school_audit_'.str_replace('-', '_', (string) $step), fn (): int => $this->perform($id, (string) $step), null, null, [$id, (string) $step, $this->folder()], two: true, check: $check);
    }

    private function perform(string $id, string $step): int
    {
        $actor = new Actor('console');
        $case = $this->proofText('auftrag');
        switch ($step) {
            case 'weisung-herausgabe':
            case 'weisung-loeschen':
                ClosedAudits::instruct($id, $step === 'weisung-loeschen' ? ClosedAudits::DELETE : ClosedAudits::HANDOVER, $case, $actor);
                $this->info('Weisung festgehalten.');
                break;
            case 'schliessen':
                ClosedAudits::close($id, $actor);
                $this->info('Geschlossen: Niemand liest diese Einträge mehr in einer Liste oder einem Export.');
                break;
            case 'herausgeben':
                $all = ClosedAudits::opened($id, fn (): array => AuditSuccession::everything($id));
                $files = ['protokoll.csv' => [AuditLog::HEADER, $all['rows']], 'dienste.csv' => [AuditLog::SERVICE_HEADER, $all['services']]];
                try {
                    foreach ($files as $name => [$header, $rows]) {
                        $path = $this->folder().'/'.$name;
                        if (@file_put_contents($path, '') === false || ! chmod($path, 0600) || @file_put_contents($path, SpreadsheetWriter::csv($header, $rows)) === false) {
                            throw new RuntimeException('Die Datei liess sich nicht schreiben.');
                        }
                    }
                    DB::transaction(function () use ($id, $case, $all, $actor): void {
                        ClosedAudits::settled($id);
                        ClosedAudits::log('access.audit.handed_over', $id, ['case' => $case, 'entries' => count($all['rows']) + count($all['services']), 'instructed' => true], $actor);
                    });
                } catch (Throwable $e) {   // ohne Nachweis keine Herausgabe, und keine Personendaten als Rest
                    foreach (array_keys($files) as $name) {
                        @unlink($this->folder().'/'.$name);
                    }
                    throw $e;
                }
                $this->info(count($all['rows']).' Einträge und '.count($all['services']).' Zugriffe von Diensten geschrieben. Die Dateien enthalten Personendaten: verschlüsselt übergeben, danach auf dem Server löschen.');
                break;
            default:
                $done = ClosedAudits::erase($id, $actor);
                $this->info("{$done['erased']} Einträge geleert, {$done['deferred']} wegen eines Halts vorgemerkt, {$done['services']} Zugriffe von Diensten gelöscht.");
        }

        return self::SUCCESS;
    }

    private function show(string $id): int
    {
        $status = ClosedAudits::status($id);
        $this->line('Weisung: '.match ($status['instruction'] ?? null) {
            ClosedAudits::HANDOVER => 'herausgeben',
            ClosedAudits::DELETE => 'löschen',
            default => 'keine',
        }.($status !== null && $status['settled'] ? ' (ausgeführt)' : ''));
        $this->line('Protokoll: '.($status !== null && $status['closed'] ? 'geschlossen' : 'offen'));
        $this->line('Laufende Halte: '.count(SecurityHolds::open($id)));
        foreach (ClosedAudits::problems($id) as $problem) {
            $this->line('- '.$problem);
        }

        return self::SUCCESS;
    }

    private function folder(): string
    {
        $folder = $this->option('ordner');

        return is_string($folder) ? rtrim($folder, '/') : '';
    }

    /** @return list<string> */
    private function folderProblems(): array
    {
        $folder = $this->folder();
        $real = $folder !== '' && is_dir($folder) ? realpath($folder) : false;
        if ($real === false || ! is_writable($real) || count((array) scandir($real)) !== 2) {
            return ['Es braucht --ordner mit einem bestehenden, leeren Ordner.'];
        }
        // auch, was der Webserver über eine Verknüpfung ausliefert (public/storage)
        foreach ([public_path(), storage_path('app/public'), ...array_values((array) config('filesystems.links', []))] as $public) {
            $public = is_string($public) ? realpath($public) : false;
            if ($public !== false && str_starts_with($real.'/', $public.'/')) {
                return ['Der Ordner liegt bei den öffentlichen Dateien. Bitte --ordner ausserhalb davon wählen.'];
            }
        }

        return [];
    }
}
