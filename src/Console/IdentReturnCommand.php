<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Accounts\IdentReturn;
use Illuminate\Console\Command;

/**
 * Eine Organisation nach einem dauerhaften Ausfall von Ident geordnet auf die lokale Anmeldung zurückführen (KONZEPT-ANMELDUNG
 * AU4; #632), siehe {@see IdentReturn}. `--auftrag` ist der schriftliche Entscheid der Schulleitung dieser Organisation bzw., mit
 * `--abgeglichen`, ihre Bestätigung des Abgleichs. Immer zu zweit.
 *
 * @internal
 */
final class IdentReturnCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:ident-rueckweg
        {organisation : ID der Organisation (UUID)}
        {--feststellung= : Geschäftsnummer der schriftlichen Feststellung des Betriebs, dass Ident dauerhaft ausfällt}
        {--ausfall-seit= : Beginn des Ausfalls, JJJJ-MM-TT; mindestens 5 Arbeitstage zurück}
        {--eingestellt : Ident wird endgültig eingestellt; statt --ausfall-seit}
        {--abgeglichen : zweiter Schritt: Die Schule hat ihre Konten mit der Personalliste abgeglichen}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Organisation nach dauerhaftem Ausfall von EduKSX-Ident auf die lokale Anmeldung zurückführen, zu zweit';

    public function handle(): int
    {
        $organization = $this->argument('organisation');
        $organization = is_string($organization) ? $organization : '';
        $finding = $this->proofText('feststellung');
        $since = $this->proofText('ausfall-seit');
        $discontinued = (bool) $this->option('eingestellt');
        if ($this->option('abgeglichen')) {
            if ($finding !== '' || $since !== '' || $discontinued) {
                return $this->refuse('--abgeglichen steht allein, mit --auftrag und --kuerzel.');
            }

            return $this->proven('access', 'ident_return_reconciled', fn (): int => $this->reconcile($organization), $organization, scope: [$organization], two: true,
                check: fn (): array => IdentTransitions::awaitsReconciliation($organization) ? [] : ['Für diese Organisation ist kein Abgleich offen.']);
        }
        if ($discontinued === ($since !== '')) {
            return $this->refuse('Entweder --ausfall-seit oder --eingestellt angeben.');
        }
        $since = $discontinued ? null : $since;

        return $this->proven('access', 'ident_return', fn (): int => $this->return($organization, $finding, $since), $organization, scope: [$organization, $finding, (string) $since], two: true,
            check: fn (): array => IdentReturn::problems($organization, $this->proofText('auftrag'), $finding, $since));
    }

    private function return(string $organization, string $finding, ?string $since): int
    {
        try {
            $result = IdentReturn::execute($organization, $this->proofText('auftrag'), $finding, $since);
        } catch (AssignmentRefused $e) {
            return $this->refuse(...$e->problems);
        }
        $this->info("Zurückgeführt. Anmeldemodus: {$result['mode']}. Gesperrte Konten: {$result['locked']}, schon vorher gesperrt: {$result['already']}, nur in dieser Organisation gesperrt: {$result['elsewhere']}.");
        $this->line('Es ging keine Mail an die Personen; die Schule informiert sie. Weiter so:');
        $this->line('1. Die Schule gleicht die Konten mit der Personalliste ab (Austritte und Sperren seit dem letzten Bestandsabgleich). Danach derselbe Befehl mit --abgeglichen, zu zweit.');
        $this->line('2. Erste Person der Rechteverwaltung: Konto auf Passwort umstellen, eduksx:konto-sperre --aufheben, eduksx:erster-admin.');
        $this->line('3. Alle weiteren Konten stellt die Kontoverwaltung nach Prüfung der Identität um und entsperrt sie. Ruhende Rollen vergibt eine andere Person einzeln neu.');

        return self::SUCCESS;
    }

    private function reconcile(string $organization): int
    {
        try {
            IdentReturn::reconcile($organization, $this->proofText('auftrag'));
        } catch (AssignmentRefused $e) {
            return $this->refuse(...$e->problems);
        }
        $this->info('Abgleich festgehalten. Entsperrt ist noch niemand: Jedes Konto wird einzeln umgestellt und entsperrt.');

        return self::SUCCESS;
    }

    private function refuse(string ...$problems): int
    {
        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
