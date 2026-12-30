<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\EmergencyAccountSetup;
use EduKSX\Core\Auth\Totp;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\EmergencyAccess;
use EduKSX\Core\Federation\EmergencyAccounts;
use EduKSX\Core\Federation\Federation;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Die zwei Notfallkonten verwalten (KONZEPT-ANMELDUNG NK1–NK4, #352): nur auf dem Server und auf Auftrag. Zugangsdaten erscheinen
 * einmal auf der Konsole; gespeichert wird erst, wenn der Code aus der App stimmt.
 *
 * @internal
 */
final class EmergencyAccountCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:notfallkonto
        {aktion=status : status, anlegen, zuruecksetzen, sperren oder entfernen}
        {nummer? : 1 oder 2}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Die zwei Notfallkonten für den Ausfall des Anbieters verwalten';

    private const ATTEMPTS = 3;

    public function handle(): int
    {
        $accounts = Federation::accounts();
        if (! $accounts instanceof EmergencyAccounts) {
            return $this->refuse(['Das Modul führt seine Notfallkonten nicht über den Core (EmergencyAccounts).']);
        }
        $action = $this->argument('aktion');
        if ($action === 'status') {
            return $this->status($accounts);
        }
        if (! in_array($action, ['anlegen', 'zuruecksetzen', 'sperren', 'entfernen'], true)) {
            return $this->refuse(['Aktion: status, anlegen, zuruecksetzen, sperren oder entfernen.']);
        }
        $number = $this->argument('nummer');
        $number = is_numeric($number) ? (int) $number : 0;
        $account = in_array($number, EmergencyAccess::NUMBERS, true) ? $accounts->emergencyAccount($number) : null;
        // Neue Zugangsdaten nur zu zweit (ZF10); Sperren und Entfernen nehmen nur Rechte weg
        $two = in_array($action, ['anlegen', 'zuruecksetzen'], true);
        $step = ['anlegen' => 'create', 'zuruecksetzen' => 'reset', 'sperren' => 'lock', 'entfernen' => 'remove'][$action];

        return $this->proven('breakglass', $step, fn (): int => $this->change($accounts, $action, $number, $account !== null), null, $account !== null ? (string) $account->getAuthIdentifier() : null, [(string) $number],
            two: $two && ($action === 'anlegen') === ($account === null), setup: $action === 'anlegen', always: $action === 'sperren', ownNotice: true);
    }

    private function change(AccountResolver&EmergencyAccounts $accounts, string $action, int $number, bool $existed): int
    {
        $reference = $this->proofText('auftrag');
        $problems = EmergencyAccountSetup::referenceProblems($number, $reference);
        if ($problems !== []) {
            return $this->refuse($problems);
        }
        $account = $accounts->emergencyAccount($number);
        if ($existed !== ($account !== null)) {   // davon hing ab, ob es zwei Personen braucht
            return $this->refuse(["Notfallkonto {$number} hat sich soeben geändert. Bitte nochmals starten."]);
        }
        if ($action === 'anlegen' && $account !== null) {
            return $this->refuse(["Notfallkonto {$number} besteht schon. Neue Zugangsdaten gibt es mit «zuruecksetzen»."]);
        }
        if ($action !== 'anlegen' && $account === null) {
            return $this->refuse(["Notfallkonto {$number} besteht nicht."]);
        }
        try {
            return $account === null || $action === 'zuruecksetzen' ? $this->issue($number, $reference) : $this->end($action, $number, $account, $reference);
        } catch (AssignmentRefused $e) {
            return $this->refuse($e->problems);
        } catch (QueryException $e) {   // ihr Text enthält die Werte der Abfrage, auch Hash und Schlüssel: nie ausgeben oder protokollieren
            Log::error('eduksx.emergency.command_failed', ['action' => $action, 'number' => $number, 'code' => $e->getCode()]);

            return $this->refuse(['Die Datenbank hat den Schritt abgewiesen (Code '.$e->getCode().'). Bitte Stand mit «status» prüfen.']);
        }
    }

    private function status(AccountResolver&EmergencyAccounts $accounts): int
    {
        foreach (EmergencyAccess::NUMBERS as $number) {
            $this->line("Notfallkonto {$number}: ".EmergencyAccess::describe(EmergencyAccess::problem($accounts, $number)));
        }
        $problems = EmergencyAccountSetup::problems();
        foreach ($problems as $problem) {
            $this->warn($problem);
        }
        if (! $accounts->emergencyAccountsReady()) {
            $this->warn('Das Modul lässt das Umschalten des Anmeldemodus noch nicht zu.');
        }

        return $problems === [] && EmergencyAccess::ready($accounts) ? self::SUCCESS : self::FAILURE;
    }

    private function end(string $action, int $number, Authenticatable $account, string $reference): int
    {
        if ($action === 'sperren') {
            $withdrawn = EmergencyAccountSetup::lock($number, $account, $reference);
            $this->info("Notfallkonto {$number} gesperrt, Sitzungen beendet.");
            if (! $withdrawn) {
                $this->warn('Die Rolle liess sich nicht entziehen. Sie wirkt nicht, solange das Konto gesperrt ist. Bitte später nochmals sperren.');
            }

            return self::SUCCESS;
        }
        if ($this->input->isInteractive() && ! $this->confirm("Notfallkonto {$number} endgültig entfernen?")) {
            return self::FAILURE;
        }
        EmergencyAccountSetup::remove($number, $account, $reference);
        $this->info("Notfallkonto {$number} entfernt.");

        return self::SUCCESS;
    }

    private function issue(int $number, string $reference): int
    {
        $problems = [...EmergencyAccountSetup::problems(), ...EmergencyAccountSetup::linkProblems($number)];
        if (! $this->input->isInteractive()) {
            $problems[] = 'Der Befehl fragt nach dem Code aus der App und braucht darum eine Eingabe am Bildschirm.';
        }
        if ($problems !== []) {
            return $this->refuse($problems);
        }
        $credentials = EmergencyAccountSetup::credentials($number);
        $this->info("Notfallkonto {$number}: Zugangsdaten, nur jetzt sichtbar");
        $this->line('Anmeldename: '.$credentials['login']);
        $this->line('Passwort: '.$credentials['password']);
        $this->line('Schlüssel für die Authenticator-App: '.trim(chunk_split($credentials['secret'], 4, ' ')));
        $this->line('Passwort und Schlüssel getrennt und versiegelt hinterlegen, danach die Konsole leeren.');
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $code = $this->ask('Code aus der App');
            $step = is_string($code) ? Totp::verify($credentials['secret'], $code) : null;
            if ($step !== null) {
                EmergencyAccountSetup::store($number, $credentials, $step, $reference);
                $this->info("Notfallkonto {$number} ist bereit. Die Meldung geht an die Funktionsadressen.");

                return self::SUCCESS;
            }
            $this->error('Der Code stimmt nicht.');
        }

        return $this->refuse(['Abgebrochen, nichts gespeichert. Die angezeigten Zugangsdaten gelten nicht.']);
    }

    /** @param  list<string>  $problems */
    private function refuse(array $problems): int
    {
        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
