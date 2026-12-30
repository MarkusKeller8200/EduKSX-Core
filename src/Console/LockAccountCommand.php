<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\ManagedAccounts;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Konto auf dem Server sperren oder entsperren (KONZEPT-ANMELDUNG ZF9, #554): für Konten, die sich in der Benutzerverwaltung
 * nicht sperren lassen (Plattformrollen, mehrere Organisationen, letztes Konto der Verwaltung) oder für deren
 * Entsperrung dort die zweite Person fehlt. Sperren geht allein und auch bei gestörtem Protokoll, Entsperren nur zu zweit.
 *
 * @internal
 */
final class LockAccountCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:konto-sperre
        {konto : ID des Kontos}
        {--organisation= : ID der Organisation; ohne Angabe ein Konto der Plattform}
        {--grund= : Grund der Sperre: left, unused, requested oder suspected_misuse}
        {--aufheben : entsperren; braucht eine zweite Person}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Konto sperren oder entsperren, wenn es in der Benutzerverwaltung nicht geht';

    public function handle(): int
    {
        if (! $this->laravel->bound(ManagedAccounts::class)) {
            return $this->refuse('Das Modul führt seine Konten nicht über die Benutzerverwaltung des Core (ManagedAccounts).');
        }
        $account = $this->argument('konto');
        $account = is_string($account) ? $account : '';
        $organization = $this->proofText('organisation');
        $organization = $organization !== '' ? $organization : null;
        $lift = (bool) $this->option('aufheben');
        $reason = $this->proofText('grund');
        if ($lift === ($reason !== '')) {
            return $this->refuse('Entweder --grund zum Sperren oder --aufheben zum Entsperren angeben.');
        }

        return $this->proven('accounts', $lift ? 'unlock' : 'lock', function () use ($account, $organization, $lift, $reason): int {
            $management = $this->laravel->make(AccountManagement::class);
            try {
                $lift ? $management->unlockOnServer($account, $organization, $this->proofText('auftrag')) : $management->lockOnServer($account, $organization, $reason, $this->proofText('auftrag'));
            } catch (ValidationException $e) {
                return $this->refuse($e->getMessage());
            }
            $this->info($lift ? 'Entsperrt. Die Person kann sich wieder anmelden.' : 'Gesperrt. Alle Sitzungen sind beendet.');

            return self::SUCCESS;
        }, $organization, $account, [(string) $organization], two: $lift, always: ! $lift);
    }

    private function refuse(string $problem): int
    {
        $this->error($problem);

        return self::FAILURE;
    }
}
