<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\RoleRequest;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Letzter Weg für eine im Modul gespeicherte Sperre von Konto oder Modul, die sich in der Oberfläche nicht mehr aufheben
 * lässt, z. B. weil sie aus der Zeit vor dem Anschluss an Ident stammt (Rollenkonzept F108 b; #442). Sperren, die Ident
 * führt, hebt nur Ident auf. Ist die Adresse von Ident ausgetragen, hebt dieser Befehl auch stehen gebliebene Sperren aus
 * Ident auf, dann mit zwei Personen (Architektur MX21; #476). Die Auftragsreferenz ist Pflicht und steht im Sicherheitsprotokoll; sie enthält keine Namen.
 *
 * @internal
 */
final class LiftLockCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:sperre-aufheben {organisation : ID der Organisation oder «plattform»} {konto? : Konto-ID; ohne Angabe die Sperre des Moduls} {--durch= : Konto-ID der handelnden Person, nötig bei einer Sperre aus Ident} {--bestaetigt-durch= : Konto-ID der zweiten Person, nötig bei einer Sperre aus Ident}'.CommandProof::OPTIONS_TWO;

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
        [$kind, $id] = is_string($account) && $account !== '' ? [AccessState::ACCOUNT, $account] : [AccessState::MODULE, Module::key()];
        $people = array_map(fn (string $option): string => is_string($value = $this->option($option)) ? trim($value) : '', ['durch', 'bestaetigt-durch']);
        $ident = Str::isUuid($organizationId) && AccessState::liftsIdentLock($organizationId, $kind, $id);
        $target = $kind === AccessState::ACCOUNT ? self::known($id) : null;

        // Immer zu zweit: Aufheben gibt Zugang zurück, auch jenen eines Organisations-Admins (E72, ZF9).
        // Fehlen die zwei Konten, gibt es keinen Antrag: Der Schritt weist ab, und auch das steht im Protokoll
        return $this->proven('access', $ident ? 'lift_ident_lock' : 'lift_lock', fn (): int => $this->lift($organizationId, $kind, $id, $ident ? $people : []),
            $organizationId === AccessState::PLATFORM ? null : $organizationId, $target, [$organizationId, $kind, $id, ...$people], two: ! $ident || self::separate($id, $people));
    }

    /**
     * @param  list<string>  $people  die zwei Personen bei einer Sperre aus Ident, sonst leer
     */
    private function lift(string $organizationId, string $kind, string $id, array $people): int
    {
        $reference = $this->proofText('auftrag');
        if (! Str::isUuid($organizationId) || preg_match(RoleRequest::REFERENCE_PATTERN, $reference) !== 1) {
            $this->error('Es braucht die ID der Organisation (oder «plattform») und --auftrag mit der Geschäfts- oder Beschlussnummer (Buchstaben, Ziffern, Punkt, Schrägstrich, Bindestrich; höchstens 50 Zeichen).');

            return self::FAILURE;
        }
        if (AccessState::liftsIdentLock($organizationId, $kind, $id) && ! self::separate($id, $people)) {
            $this->error('Diese Sperre stammt aus Ident. Sie braucht zwei verschiedene Personen mit einem Konto im Modul: --durch und --bestaetigt-durch, keine davon das gesperrte Konto.');

            return self::FAILURE;
        }
        if ($kind === AccessState::ACCOUNT && IdentTransitions::awaitsReconciliation($organizationId)) {
            $this->error('Die Schule hat ihre Konten noch nicht mit der Personalliste abgeglichen (eduksx:ident-rueckweg --abgeglichen). Bis dahin bleibt jedes Konto gesperrt.');

            return self::FAILURE;
        }
        // Aufheben und Einträge gehören zusammen: ohne Nachweis bleibt die Sperre
        $lifted = DB::transaction(function () use ($organizationId, $kind, $id, $reference, $people): bool {
            if (! AccessState::lift($organizationId, $kind, $id)) {
                return false;
            }
            $target = $kind === AccessState::ACCOUNT ? self::known($id) : $id;
            $target = $target !== null ? ['type' => $kind, 'id' => $target] : null;
            $details = ['reference' => $reference, 'source' => $people === [] ? AccessState::LOCAL : AccessState::IDENT];
            foreach ($people === [] ? ['resumed' => null] : ['resumed' => $people[0], 'resume_confirmed' => $people[1]] as $step => $person) {
                // je Person ein Eintrag: So findet sie die Auskunft, und ihre Angabe lässt sich vergessen
                $actorId = $person !== null && Str::isUuid($person) ? $person : null;
                SecurityLog::step("access.{$kind}.{$step}", $target, 'ok', $organizationId === AccessState::PLATFORM ? null : $organizationId,
                    $details + ($person !== null && $actorId === null ? ['by' => $person] : []), 'command', new Actor('console', $actorId));
            }

            return true;
        });
        if (! $lifted) {
            $this->error('Im Modul ist keine solche Sperre gespeichert. Sperren von Ident hebt nur Ident auf.');

            return self::FAILURE;
        }
        $this->line('Im Modul gespeicherte Sperre aufgehoben und protokolliert.');
        if (AccessState::isBlocked($organizationId, $kind, $id)) {
            $this->warn('Gesperrt bleibt trotzdem: Ident führt weiterhin eine Sperre. Sie lässt sich nur dort aufheben.');
        }

        return self::SUCCESS;
    }

    /** Eine Kennung aus Ident gehört nicht ins Protokoll (MX16): nur nennen, was das Modul als Konto kennt. */
    private static function known(string $id): ?string
    {
        $accounts = Federation::accounts();
        $target = IdentAccounts::of($id)['account'];

        return $accounts === null || $accounts->find($target) !== null ? $target : null;
    }

    /**
     * Zwei bekannte, nicht gesperrte Konten im Modul, die verschiedenen Personen gehören und nicht der gesperrten, auch nicht unter einer
     * Kennung aus Ident (MX21)?
     *
     * @param  list<string>  $people
     */
    private static function separate(string $locked, array $people): bool
    {
        $seen = array_map(strtolower(...), LocalStanding::references($locked));
        $accounts = Federation::accounts();
        if ($accounts === null) {
            return false;
        }
        foreach ($people as $person) {
            $account = $person !== '' && preg_match('/[@\s]/', $person) !== 1 ? $accounts->find($person) : null;
            $own = $account !== null && ! $accounts->isLocked($account) ? array_map(strtolower(...), LocalStanding::references((string) $account->getAuthIdentifier())) : [];
            if ($own === [] || array_intersect($own, $seen) !== []) {
                return false;
            }
            $seen = [...$seen, ...$own];
        }

        return count($people) === 2;
    }
}
