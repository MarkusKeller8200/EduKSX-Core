<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\RoleRequest;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Letzter Weg für eine im Modul gespeicherte Sperre von Konto oder Modul, die sich in der Oberfläche nicht mehr aufheben
 * lässt, z. B. weil sie aus der Zeit vor dem Anschluss an Ident stammt (Rollenkonzept F108 b; #442). Sperren, die Ident
 * führt, hebt nur Ident auf. Die Auftragsreferenz ist Pflicht und steht im Sicherheitsprotokoll; sie enthält keine Namen.
 *
 * @internal
 */
final class LiftLockCommand extends Command
{
    protected $signature = 'eduksx:sperre-aufheben {organisation : ID der Organisation oder «plattform»} {konto? : Konto-ID; ohne Angabe die Sperre des Moduls} {--auftrag= : Geschäfts- oder Beschlussnummer des schriftlichen Auftrags}';

    protected $description = 'Im Modul gespeicherte Sperre eines Kontos oder des Moduls auf Auftrag aufheben';

    public function handle(): int
    {
        if (! AccessState::enabled() || ! Schema::hasTable('access_states') || ! SecurityLog::installed()) {
            $this->error('Nur mit eingeschaltetem Sperrstand und eingerichtetem Sicherheitsprotokoll.');

            return self::FAILURE;
        }
        $organization = $this->argument('organisation');
        $organizationId = $organization === 'plattform' ? AccessState::PLATFORM : (is_string($organization) ? strtolower($organization) : '');
        $account = $this->argument('konto');
        $reference = $this->option('auftrag');
        $reference = is_string($reference) ? trim($reference) : '';
        if (! Str::isUuid($organizationId) || preg_match(RoleRequest::REFERENCE_PATTERN, $reference) !== 1) {
            $this->error('Es braucht die ID der Organisation (oder «plattform») und --auftrag mit der Geschäfts- oder Beschlussnummer (Buchstaben, Ziffern, Punkt, Schrägstrich, Bindestrich; höchstens 50 Zeichen).');

            return self::FAILURE;
        }
        [$kind, $id] = is_string($account) && $account !== '' ? [AccessState::ACCOUNT, $account] : [AccessState::MODULE, Module::key()];
        if (! AccessState::lift($organizationId, $kind, $id)) {
            $this->error('Im Modul ist keine solche Sperre gespeichert. Sperren von Ident hebt nur Ident auf.');

            return self::FAILURE;
        }
        // eine Kennung aus Ident gehört nicht ins Protokoll (MX16): nur nennen, was das Modul als Konto kennt
        $own = $kind === AccessState::MODULE || Federation::accounts() === null || Federation::accounts()->find($id) !== null;
        SecurityLog::step("access.{$kind}.resumed", $own ? ['type' => $kind, 'id' => $id] : null, 'ok', $organizationId === AccessState::PLATFORM ? null : $organizationId,
            ['reference' => $reference, 'source' => AccessState::LOCAL], 'command', new Actor('console'));
        $this->line('Im Modul gespeicherte Sperre aufgehoben und protokolliert.');
        if (AccessState::isBlocked($organizationId, $kind, $id)) {
            $this->warn('Gesperrt bleibt trotzdem: Ident führt weiterhin eine Sperre. Sie lässt sich nur dort aufheben.');
        }

        return self::SUCCESS;
    }
}
