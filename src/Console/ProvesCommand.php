<?php

namespace EduKSX\Core\Console;

use Closure;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Heikler Befehl mit Nachweis (Architektur KONZEPT-ROLLEN §8o; #555), siehe {@see CommandProof}.
 *
 * @internal
 *
 * @phpstan-require-extends Command
 */
trait ProvesCommand
{
    /**
     * @param  'access'|'accounts'|'breakglass'  $area
     * @param  Closure(): int  $run  führt den Schritt aus; alles ausser SUCCESS gilt als abgewiesen
     * @param  list<string>  $scope  weitere Angaben, die beim Bestätigen gleich sein müssen
     * @param  bool  $two  Zwei Personen nötig?
     * @param  bool  $setup  Erste Einrichtung: in Entwicklung und Test genügt eine Person (SB3)
     * @param  bool  $always  Schutz geht vor Nachweis: läuft auch, wenn sich der Eintrag nicht schreiben lässt (NK4)
     * @param  bool  $ownNotice  Der Schritt meldet seine Ausführung selbst
     * @param  (Closure(): list<string>)|null  $check  was dem Schritt noch fehlt; geprüft beim Antrag und beim Bestätigen
     */
    private function proven(string $area, string $step, Closure $run, ?string $organizationId = null, ?string $account = null, array $scope = [],
        bool $two = false, bool $setup = false, bool $always = false, bool $ownNotice = false, ?Closure $check = null): int
    {
        $two = $two && ! ($setup && CommandProof::setupAlone());
        $organizationId = $organizationId !== null && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $organizationId) === 1 ? strtolower($organizationId) : null;
        $scope = [...$scope, (string) $account];   // auch eine unzulässige Kennung muss beim Bestätigen gleich sein; gespeichert wird nur der Hash
        $account = $account !== null && self::isReference($account) ? $account : null;
        $proof = new CommandProof($area, (string) $this->getName(), $step, $this->proofText('auftrag'), $this->proofText('kuerzel'), $organizationId, $account, $scope);
        if (! $always && ! SecurityLog::installed()) {
            $this->error('Das Sicherheitsprotokoll fehlt; bitte die Migrationen ausführen.');

            return self::FAILURE;
        }
        try {
            $problems = $proof->problems($two) ?: ($check !== null ? $check() : []);
            if ($problems !== []) {
                throw new AssignmentRefused($problems);
            }
            if ($two && ! $this->option('bestaetigen')) {
                $until = $proof->request($always);
                $this->reportNotice($area, $proof->notify('requested'));
                $this->info('Beantragt, noch nichts geändert. Eine zweite Person meldet sich selbst am Server an und führt denselben Befehl mit ihrem Kürzel und --bestaetigen aus, bis '
                    .$until->setTimezone('Europe/Zurich')->format('d.m.Y, H:i').' Uhr.');

                return self::SUCCESS;
            }
            if ($two) {
                $proof->claim($always);
            }
        } catch (AssignmentRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }
            $this->finish($proof, 'denied', $always, true);

            return self::FAILURE;
        } catch (QueryException $e) {
            return $this->broken($proof, $e);
        }
        try {
            $status = $run();
        } catch (Throwable $e) {
            rescue(fn () => $proof->giveBack());
            if ($e instanceof QueryException) {
                return $this->broken($proof, $e);
            }
            $this->finish($proof, 'failed', true, true);
            throw $e;
        }
        if ($status !== self::SUCCESS) {
            $proof->giveBack();
        }
        $this->finish($proof, $status === self::SUCCESS ? 'executed' : 'denied', $always, $status !== self::SUCCESS || ! $ownNotice);

        return $status;
    }

    /** Fehler der Datenbank: Ihr Text enthält die Werte der Abfrage, auch Konto und Kürzel, und steht darum nirgends. */
    private function broken(CommandProof $proof, QueryException $e): int
    {
        Log::error('eduksx.command.failed', ['command' => (string) $this->getName(), 'code' => $e->getCode()]);
        $this->error('Die Datenbank hat den Schritt abgewiesen (Code '.$e->getCode().'). Bitte den Stand prüfen.');
        $this->finish($proof, 'failed', true, true);

        return self::FAILURE;
    }

    /**
     * Stabile Referenz eines Kontos? Adressen und Namen gehören weder in den Antrag noch ins Protokoll (SB5): Zählt nur, was das
     * Modul als Konto kennt, eine UUID oder, wenn das Modul keine Auskunft gibt, eine Kennung mit Ziffer.
     */
    private static function isReference(string $account): bool
    {
        if (preg_match('/^[^@\s]{1,255}$/', $account) !== 1) {
            return false;
        }
        $accounts = Federation::accounts();

        return Str::isUuid($account) || ($accounts !== null ? $accounts->find($account) !== null : preg_match('/[0-9]/', $account) === 1);
    }

    /** @param  key-of<CommandProof::OUTCOMES>  $outcome */
    private function finish(CommandProof $proof, string $outcome, bool $quiet, bool $mail): void
    {
        try {
            $proof->log($outcome);
        } catch (Throwable $e) {
            CommandProof::failed($e);
            if (! $quiet) {
                $this->error('Der Eintrag im Sicherheitsprotokoll liess sich nicht schreiben. Bitte den Vorgang von Hand festhalten.');
            }
        }
        $this->reportNotice($proof->area, $proof->notify($outcome, $mail));
    }

    /** @param  'access'|'accounts'|'breakglass'  $area */
    private function reportNotice(string $area, bool $sent): void
    {
        if (! $sent) {
            $this->warn('Es ging keine Meldung an eine Funktionsadresse. '.trim((string) CommandProof::undelivered($area).' Bitte den Lauf von Hand melden.'));
        }
    }

    private function proofText(string $name): string
    {
        $value = $this->option($name);

        return is_string($value) ? trim($value) : '';
    }
}
