<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\EmergencyRole;
use EduKSX\Core\Access\IdentAccessClient;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Sperr- und Sicherheitsversionsstand mit Ident abgleichen (Rollenkonzept R38, E52; #159). Läuft jede Minute für alle
 * Organisationen mit lokalem Stand und, wenn das Manifest Rechte der Plattform kennt, für die Plattform (E62). Ein misslungener Abgleich gibt nichts frei: Der Stand veraltet nach 2 Minuten.
 *
 * @internal
 */
final class AccessStateCommand extends Command
{
    protected $signature = 'eduksx:zugriffsstand {--status : nur den lokalen Stand je Organisation zeigen} {--voll : den vollständigen Stand holen (täglich, E57)}';

    protected $description = 'Sperr- und Sicherheitsversionsstand mit Ident abgleichen';

    public function handle(): int
    {
        if (! AccessState::enabled() || ! Schema::hasTable('access_states')) {
            $this->line('Sperrstand nicht eingeschaltet.');

            return self::SUCCESS;
        }
        if (! Schema::hasColumn('access_state_entries', 'kept_from') || ! Schema::hasColumn('access_states', 'released') || (Schema::hasTable('access_assignments') && ! Schema::hasColumn('access_assignments', 'resumed_at'))) {
            $this->error('Migrationen fehlen (php artisan vendor:publish --tag=eduksx-access-state-migrations und --tag=eduksx-access-assignment-migrations, dann migrate): Bis dahin scheitert jede Zugriffsprüfung.');

            return self::FAILURE;
        }
        if (! $this->option('status')) {
            AccessState::suspend();   // vor jeder anderen Prüfung: ein Unterbruch wird immer vermerkt (MX21)
        }
        if (AccessState::localUnconfirmed()) {
            $this->error('Lokaler Betrieb ist in Produktion nicht bestätigt (EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION): Die Zugriffsprüfung verweigert alles.');

            return self::FAILURE;
        }
        if (AccessState::besideRefused()) {
            $this->warn('Lokale Zuweisungen neben Ident bleiben aus, es gelten nur Rollen aus Ident (E108). Es fehlt:');
            foreach (AccessState::besideProblems() as $problem) {
                $this->warn('  - '.$problem);
            }
        }
        foreach (EmergencyRole::problems() as $problem) {
            $this->warn($problem);
        }
        if ($this->option('status') && AccessState::beside() && AccessState::platformNeeded()) {
            if (in_array(config('eduksx.access_platform.emergency_role'), [null, ''], true)) {
                $this->warn('Keine Rolle für Notfallkonten bestimmt (eduksx.access_platform.emergency_role): Fällt Ident aus, hat niemand ein Plattformrecht.');
            }
            $roles = EmergencyRole::status();
            $this->line('Notfallkonten mit fester Rolle: '.count($roles).implode('', array_map(fn (array $role): string => ', seit '.$role['since'].($role['effective'] ? '' : ' (wirkt nicht)'), $roles)));
        }
        if (! $this->option('status')) {
            $this->catchUp();
            AccessState::purge();
            IdentTransitions::connect();
        }
        $organizations = AccessState::organizations();
        if (AccessState::platformNeeded()) {
            $organizations[] = AccessState::PLATFORM;   // Stand der Plattform für dieses Modul (E62)
        }
        if ($this->option('status') || ! AccessState::ident() || ! IdentAccessClient::configured()) {
            foreach ($organizations as $organizationId) {
                $this->line(($organizationId === AccessState::PLATFORM ? 'Plattform' : $organizationId).': Version '.(AccessState::securityVersion($organizationId) ?? 0).(AccessState::isStale($organizationId) ? ', veraltet' : ', aktuell')
                    .(AccessState::ident() && AccessState::released($organizationId) === null ? ', ohne freigegebenen Stand der Rechte' : ''));
            }
            if ($this->option('status') || ! AccessState::ident()) {
                if (! $this->option('status')) {
                    $this->line('Lokaler Betrieb: kein Abgleich.');
                }

                return self::SUCCESS;
            }
            $this->error('Kein Abgleich: Adresse (https) oder Dienst-Token von Ident fehlt. Der Stand veraltet.');

            return self::FAILURE;
        }
        $waiting = AccessState::awaitingCount();
        $failed = 0;
        foreach ($organizations as $organizationId) {
            $failed += AccessState::sync($organizationId, (bool) $this->option('voll')) ? 0 : 1;
        }
        $resumed = $waiting - ($waiting > 0 ? AccessState::awaitingCount() : 0);
        if ($resumed > 0 && SecurityLog::installed()) {
            SecurityLog::step('access.ident.resumed', null, 'ok', null, ['states' => $resumed], null, Actor::system());
        }
        if ($waiting > $resumed) {
            $this->warn(($waiting - $resumed).' Stand/Stände warten nach einem Unterbruch noch auf den Abgleich. Bis dahin gelten dort keine Rollen aus Ident, und verknüpfte Konten melden sich nicht lokal an (MX21).');
        }
        $this->line(count($organizations).' Stand/Stände abgeglichen, '.$failed.' misslungen.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Datenbank ohne den eigenen Befehl zurückgespielt: Ruheregister anwenden, dann der Pflichtlauf (F108 n). */
    private function catchUp(): void
    {
        if (! RestRegister::behind()) {
            return;
        }
        try {
            RestRegister::restored();
            IdentReconciliation::markRestored();
            $this->warn('Die Datenbank lag hinter dem Ruheregister; es ist angewendet. Bis zum Pflichtlauf wirken nur Notfallkonten. Bitte auch das Löschregister anwenden (eduksx:loeschregister --anwenden): Gelöschte Konten können zurück sein.');
        } catch (ErasureRegisterUnavailable $e) {
            $this->error($e->getMessage().' Bis dahin wirken nur Notfallkonten.');
        }
    }
}
