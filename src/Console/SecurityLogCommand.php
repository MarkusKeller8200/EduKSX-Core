<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AllowedRepeats;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sicherheitsprotokoll prüfen und Prüfpunkt ins Protokoll schreiben (DB-Standard A7); --prune leert nach Frist
 * (A7a: leere Hülle, Fristen je Kategorie) und meldet Halte, deren Überprüfung fällig ist.
 *
 * @internal
 */
final class SecurityLogCommand extends Command
{
    protected $signature = 'eduksx:sicherheitsprotokoll {--prune : Einträge nach Ablauf ihrer Frist leeren (Grundfrist 1 Jahr, Rechteverwaltung 5 Jahre)}';

    protected $description = 'Hash-Kette des Sicherheitsprotokolls prüfen und Prüfpunkt schreiben';

    public function handle(): int
    {
        if (! SecurityLog::installed()) {
            $this->warn('Tabelle fehlt: php artisan vendor:publish --tag=eduksx-security-migrations');

            return self::SUCCESS;
        }
        if ($this->option('prune')) {
            CommandProof::prune();   // verfallene Anträge für heikle Befehle (#555)
            $this->line(SecurityLog::prune().' Eintrag/Einträge gelöscht.');
        }
        try {
            AccessAudit::flushDenied();   // zusammengefasste Ablehnungen abschliessen (F81 d)
        } catch (Throwable $e) {
            Log::warning('eduksx.security.denied_flush_failed', ['exception' => $e::class]);
        }
        try {
            AllowedRepeats::flush();   // zusammengefasste erlaubte Zugriffe abschliessen (E105)
        } catch (Throwable $e) {
            Log::warning('eduksx.security.allowed_flush_failed', ['exception' => $e::class]);
        }
        try {
            AuditHolds::prune();   // verfallene und alte Anträge auf einen Halt (E76)
        } catch (Throwable $e) {
            Log::warning('eduksx.security.hold_requests_prune_failed', ['exception' => $e::class]);
        }
        $expired = SecurityHolds::expire();
        if ($expired > 0) {
            $this->warn("{$expired} Halt(e) nach der Höchstdauer von ".SecurityHolds::MAX_YEARS.' Jahren aufgehoben.');
            Log::warning('eduksx.security.holds_expired', ['count' => $expired]);
        }
        $escalated = SecurityHolds::escalate();
        if ($escalated > 0) {
            $this->warn("{$escalated} Halt(e) seit über ".SecurityHolds::ESCALATE_DAYS.' Tagen ohne Überprüfung: dem Schulpräsidium gemeldet.');
        }
        $overdue = SecurityHolds::overdue();
        if ($overdue > 0) {
            $this->warn("{$overdue} Halt(e) mit fälliger Überprüfung: prüfen, verlängern oder aufheben.");
            Log::warning('eduksx.security.holds_overdue', ['count' => $overdue]);
        }
        $result = SecurityLog::checkpoint();
        if (! $result['valid']) {
            $this->error("Kette gebrochen bei Eintrag {$result['broken_at']}.");

            return self::FAILURE;
        }
        $this->info("{$result['entries']} Einträge, Kette gültig.");
        if ($result['erased'] > 0) {
            $this->line("Davon leere Hüllen nach Ablauf der Frist: {$result['erased']}.");
        }
        $this->line('Prüfpunkt: '.($result['last_hash'] ?? '–'));

        return self::SUCCESS;
    }
}
