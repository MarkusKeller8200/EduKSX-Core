<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Federation\PasskeyEnforcementRefused;
use Illuminate\Console\Command;

/**
 * Stand der Passkey-Durchsetzung anzeigen, im Notfall ausschalten und im Zeitplan nachführen (KONZEPT-ANMELDUNG §3d;
 * #396, #413). Einschalten geht nur in der Oberfläche mit Passkey, nie hier. Ausschalten braucht Auftrag und zwei
 * Personen (Rollenkonzept F136 i, #617).
 *
 * @internal
 */
final class PasskeyEnforcementCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:passkey-durchsetzung
        {stand? : nur «off» (Notfall auf dem Server)}
        {--konto= : interne ID des Kontos, das ausschaltet}
        {--nachfuehren : abgelaufene Vorbereitung beenden, Einträge älter als ein Jahr löschen (Zeitplan)}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Passkey-Durchsetzung für Konten aus Ident: Stand, Notfall ausschalten';

    public function handle(): int
    {
        if (! PasskeyEnforcement::installed()) {
            $this->warn('Tabelle fehlt: php artisan vendor:publish --tag=eduksx-federation-migrations');

            return self::SUCCESS;
        }
        if ($this->option('nachfuehren')) {
            $this->line(PasskeyEnforcement::expireReady() ? 'Vorbereitung abgelaufen, Stand: off.' : 'Keine abgelaufene Vorbereitung.');
            $this->line(PasskeyEnforcement::prune().' Eintrag/Einträge gelöscht.');

            return self::SUCCESS;
        }
        $stage = $this->argument('stand');
        if (! is_string($stage) || $stage === '') {
            $this->line('Stand: '.PasskeyEnforcement::stage().(PasskeyEnforcement::available() ? '' : ' (kein Ident-Anbieter oder Anmeldemodus «local»)'));
            $end = PasskeyEnforcement::readyEndsAt();
            if ($end !== null) {
                $this->line('Vorbereitung bis: '.$end->toDateString());
            }

            return self::SUCCESS;
        }
        $account = $this->option('konto');
        if ($stage !== 'off') {
            $this->error('Auf dem Server nur «off»; Einschalten in der Oberfläche mit Passkey.');

            return self::FAILURE;
        }
        if (! is_string($account) || $account === '') {
            $this->error('--konto=<interne ID> angeben.');

            return self::FAILURE;
        }

        return $this->proven('accounts', 'enforcement_off', function () use ($account): int {
            try {
                PasskeyEnforcement::disableByCommand($account);
            } catch (PasskeyEnforcementRefused $e) {
                $this->error('Abgewiesen: '.$e->reason);

                return self::FAILURE;
            }
            $this->info('Stand: off');

            return self::SUCCESS;
        }, account: $account, two: true);
    }
}
