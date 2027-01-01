<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Accounts\PasskeyAccounts;
use EduKSX\Core\Accounts\PasskeyRequirement;
use EduKSX\Core\Accounts\StudentPasskeys;
use Illuminate\Console\Command;

/**
 * Passkey-Pflicht für lokale Konten (#424): Stand anzeigen, im Notfall ausschalten, täglicher Lauf. Einschalten geht nur in der
 * Oberfläche oder ab Werk durch den täglichen Lauf, Ausschalten hier nur mit Auftrag und zwei Personen (#617).
 *
 * @internal
 */
final class PasskeyRequirementCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:passkey-pflicht
        {stand? : nur «off» (Notfall auf dem Server)}
        {--nachfuehren : Ausnahmen beenden, Konten nach der Frist sperren, Reste löschen (Zeitplan)}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Passkey-Pflicht für lokale Konten: Stand, Notfall ausschalten';

    public function handle(): int
    {
        if (! PasskeyRequirement::installed() || ! $this->laravel->bound(PasskeyAccounts::class)) {
            $this->line('Passkey-Pflicht nicht eingerichtet (Tabellen oder Anschluss des Moduls fehlen).');

            return self::SUCCESS;
        }
        $requirement = $this->laravel->make(PasskeyRequirement::class);
        if ($this->option('nachfuehren')) {
            $result = $requirement->maintain();
            $this->line(($result['enabled'] ? 'Pflicht eingeschaltet. ' : '')."{$result['exceptions']} Ausnahme(n) beendet, {$result['deactivated']} Konto/Konten gesperrt, {$result['codes']} Einmalcode(s) gelöscht.");
            if (StudentPasskeys::installed()) {
                $students = $this->laravel->make(StudentPasskeys::class)->maintain();
                $this->line("Lernende: {$students['reports']} Zusammenfassung(en) verschickt, {$students['synced']} synchronisierte(r) Passkey(s) entfernt.");
            }

            return self::SUCCESS;
        }
        $stage = $this->argument('stand');
        if ($stage === null) {
            $since = PasskeyRequirement::enabledAt();
            $this->line($since !== null ? 'Stand: on, seit '.$since->toDateString() : 'Stand: off');
            foreach ($since === null ? $requirement->problems() : [] as $problem) {
                $this->line('- '.$problem);
            }

            return self::SUCCESS;
        }
        if ($stage !== 'off') {
            $this->error('Auf dem Server nur «off». Einschalten in der Oberfläche.');

            return self::FAILURE;
        }

        return $this->proven('accounts', 'off', function (): int {
            $this->info(PasskeyRequirement::disableOnServer($this->proofText('auftrag')) ? 'Stand: off' : 'Die Pflicht war schon aus.');

            return self::SUCCESS;
        }, two: true, always: true);   // Notausgang: geht auch bei gestörtem Protokoll
    }
}
