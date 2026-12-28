<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Accounts\PasskeyAccounts;
use EduKSX\Core\Accounts\PasskeyRequirement;
use Illuminate\Console\Command;

/**
 * Passkey-Pflicht für lokale Konten (#424): Stand anzeigen, im Notfall ausschalten, täglicher Lauf. Einschalten geht nur in der
 * Oberfläche oder ab Werk durch den täglichen Lauf.
 *
 * @internal
 */
final class PasskeyRequirementCommand extends Command
{
    protected $signature = 'eduksx:passkey-pflicht
        {stand? : nur «off» (Notfall auf dem Server)}
        {--auftrag= : Nummer des schriftlichen Auftrags, ohne Namen}
        {--nachfuehren : Ausnahmen beenden, Konten nach der Frist sperren, Reste löschen (Zeitplan)}';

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
        $reference = $this->option('auftrag');
        if ($stage !== 'off' || ! is_string($reference) || preg_match('/^[A-Za-z0-9._\/-]{1,40}$/D', $reference) !== 1) {
            $this->error('Auf dem Server nur «off», mit --auftrag=<Nummer> (ohne Namen). Einschalten in der Oberfläche.');

            return self::FAILURE;
        }
        $this->info(PasskeyRequirement::disableOnServer($reference) ? 'Stand: off' : 'Die Pflicht war schon aus.');

        return self::SUCCESS;
    }
}
