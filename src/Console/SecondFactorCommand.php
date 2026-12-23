<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\ManagedAccounts;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Zweiten Faktor auf dem Server zurücksetzen (#95, KONZEPT-ANMELDUNG ZF2): für Konten, die in der Benutzerverwaltung niemand
 * zurücksetzen kann, etwa das einzige mit den höchsten Rechten. Nur mit schriftlichem Auftrag; der Code erscheint einmal.
 *
 * @internal
 */
final class SecondFactorCommand extends Command
{
    protected $signature = 'eduksx:zweiter-faktor
        {konto : ID des Kontos}
        {--organisation= : ID der Organisation; ohne Angabe ein Konto der Plattform}
        {--auftrag= : Geschäfts- oder Beschlussnummer des schriftlichen Auftrags (Pflicht)}';

    protected $description = 'Zweiten Faktor eines Kontos zurücksetzen, wenn es in der Benutzerverwaltung nicht geht';

    public function handle(): int
    {
        if (! $this->laravel->bound(ManagedAccounts::class)) {
            return $this->refuse('Das Modul führt seine Konten nicht über die Benutzerverwaltung des Core (ManagedAccounts).');
        }
        $account = $this->argument('konto');
        $organization = $this->option('organisation');
        $reference = $this->option('auftrag');
        $reference = is_string($reference) ? trim($reference) : '';
        if (preg_match(PlatformAssignments::REFERENCE_PATTERN, $reference) !== 1) {
            return $this->refuse('--auftrag: '.PlatformAssignments::REFERENCE_HINT);
        }
        if ($this->input->isInteractive() && ! $this->confirm('Alle Faktoren dieses Kontos löschen und seine Sitzungen beenden?')) {
            return self::FAILURE;
        }
        try {
            $code = $this->laravel->make(AccountManagement::class)->resetOnServer(is_string($account) ? $account : '', is_string($organization) && $organization !== '' ? $organization : null, $reference);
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
