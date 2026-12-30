<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\ManagedAccounts;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Zweiten Faktor auf dem Server zurücksetzen (#95, KONZEPT-ANMELDUNG ZF2): für Konten, die sich in der Benutzerverwaltung
 * nicht zurücksetzen lassen: Rang 3 und 4, mehrere Organisationen oder nur eine Person der Kontoverwaltung (#554). Nur mit schriftlichem Auftrag und zwei Personen
 * (ZF10, Rollenkonzept §8o SB3); der Code erscheint einmal, bei der zweiten.
 *
 * @internal
 */
final class SecondFactorCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:zweiter-faktor
        {konto : ID des Kontos}
        {--organisation= : ID der Organisation; ohne Angabe ein Konto der Plattform}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Zweiten Faktor eines Kontos zurücksetzen, wenn es in der Benutzerverwaltung nicht geht';

    public function handle(): int
    {
        if (! $this->laravel->bound(ManagedAccounts::class)) {
            return $this->refuse('Das Modul führt seine Konten nicht über die Benutzerverwaltung des Core (ManagedAccounts).');
        }
        $account = $this->argument('konto');
        $organization = $this->option('organisation');
        $account = is_string($account) ? $account : '';
        $organization = is_string($organization) && $organization !== '' ? $organization : null;

        return $this->proven('accounts', 'reset_factor', fn (): int => $this->reset($account, $organization), $organization, $account, [(string) $organization], two: true, ownNotice: true);
    }

    private function reset(string $account, ?string $organization): int
    {
        if ($this->input->isInteractive() && ! $this->confirm('Alle Faktoren dieses Kontos löschen und seine Sitzungen beenden?')) {
            return self::FAILURE;
        }
        try {
            $code = $this->laravel->make(AccountManagement::class)->resetOnServer($account, $organization, $this->proofText('auftrag'));
        } catch (ValidationException $e) {
            return $this->refuse($e->getMessage());
        }
        $this->info('Zurückgesetzt. Der Link geht an die Adresse der Person und gilt '.AccountManagement::LINK_MINUTES.' Minuten.');
        $this->line('Code, nur jetzt sichtbar: '.$code);
        $this->line('Den Code persönlich übergeben, nie per Mail. Danach die Konsole leeren.');

        return self::SUCCESS;
    }

    private function refuse(string $problem): int
    {
        $this->error($problem);

        return self::FAILURE;
    }
}
