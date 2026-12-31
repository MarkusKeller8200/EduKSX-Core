<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformRelease;
use EduKSX\Core\Service\ServicePlatformRoles;
use Illuminate\Console\Command;

/**
 * Wechsel der Anmeldung zu Ident freigeben (Architektur KONZEPT-ROLLEN §8p PE2; #563): zeigt, welche lokalen Plattformrollen ruhen
 * werden und welche bleiben, und prüft die Voraussetzungen nach PE3. Umgeschaltet wird danach in der Oberfläche, innert 7 Tagen. Die
 * Liste wird weder gespeichert noch exportiert.
 *
 * @internal
 */
final class IdentSwitchCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:ident-wechsel {modus : mixed oder federated}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Wechsel der Anmeldung zu EduKSX-Ident freigeben, zu zweit (umgeschaltet wird in der Oberfläche)';

    private const MISSING = [
        PlatformRelease::OPERATORS_MISSING => 'Es fehlen Bestätigungen: Zwei verschiedene Personen melden sich über EduKSX-Ident an und bestätigen auf der Seite «Plattformbetrieb» ihre Betriebsrolle. Sie besteht in EduKSX-Ident seit mindestens 7 Tagen; die Bestätigung gilt 7 Tage.',
        PlatformRelease::EMERGENCY_MISSING => 'Es müssen beide Notfallkonten bereit sein.',
        PlatformRelease::SERVICES_UNANNOUNCED => 'Verantwortliche Personen von Servicekonten mit einer Plattformrolle wissen es noch nicht seit 14 Tagen. Die Meldung löst der tägliche Lauf aus (eduksx:zuweisungen-pruefen).',
    ];

    public function handle(): int
    {
        $mode = $this->argument('modus');
        if (! in_array($mode, ['mixed', 'federated'], true)) {
            $this->error('Der Modus ist mixed oder federated.');

            return self::INVALID;
        }
        if (! PlatformRelease::applies()) {
            $this->info('Hier braucht es keine Freigabe: Der Modus ist nicht mehr local, oder es gibt neben EduKSX-Ident keine lokalen Plattformrollen.');

            return self::SUCCESS;
        }

        return $this->proven('access', 'ident_switch', function () use ($mode): int {
            $until = PlatformRelease::release($mode, $this->proofText('auftrag'));
            $this->info('Freigegeben bis '.$until->setTimezone('Europe/Zurich')->format('d.m.Y, H:i').' Uhr. Umgeschaltet wird in der Oberfläche.');

            return self::SUCCESS;
        }, scope: [$mode], two: true, check: function () use ($mode): array {
            $this->preview($mode);   // erst nach Auftrag und Kürzel: die Liste nennt Konten

            return $this->missing();
        });
    }

    /** @return list<string> */
    private function missing(): array
    {
        $missing = [...PlatformRelease::missing(), ...(ServicePlatformRoles::unannounced() > 0 ? [PlatformRelease::SERVICES_UNANNOUNCED] : [])];

        return [
            ...(PlatformRelease::installed() ? [] : ['Die Tabelle der Bestätigungen fehlt (php artisan vendor:publish --tag=eduksx-access-assignment-migrations, dann migrate).']),
            ...array_map(fn (string $key): string => self::MISSING[$key], $missing),
        ];
    }

    private function preview(string $mode): void
    {
        $preview = PlatformRelease::preview($mode);
        foreach (['rests' => 'Mit dem Wechsel ruhen:', 'stays' => 'Es bleiben:'] as $key => $title) {
            $this->line($title.($preview[$key] === [] ? ' keine Plattformrollen.' : ''));
            foreach ($preview[$key] as $role => $accounts) {
                $this->line('  '.$role.' ('.count($accounts).'): '.implode(', ', $accounts));
            }
        }
        $services = PlatformAssignments::serviceAccounts();
        if ($services > 0) {
            $this->warn("Servicekonten mit einer Plattformrolle: {$services}. Ihre bisherigen Tokens enden mit dem Wechsel. Bitte prüfen, dass jeder Dienst, der weiterläuft, schon ein Token von EduKSX-Ident hat.");
        }
    }
}
