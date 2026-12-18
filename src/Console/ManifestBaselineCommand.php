<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\ManifestReleases;
use EduKSX\Core\Access\MappingRefused;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Ersten freigegebenen Stand des Berechtigungsmanifests für eine bestehende Organisation festhalten (Rollenkonzept
 * R28, R29; #157), wenn die Freigabe je Organisation nachträglich eingeschaltet wird. Nur solange die Organisation
 * keinen aktiven Stand hat; alles Weitere gibt die Schule selbst frei. Die Auftragsreferenz ist Pflicht und steht im
 * Sicherheitsprotokoll; sie enthält keine Namen.
 *
 * @internal
 */
final class ManifestBaselineCommand extends Command
{
    protected $signature = 'eduksx:manifest-freigeben {organisation : ID der Organisation (UUID)} {--auftrag= : Geschäfts- oder Beschlussnummer des schriftlichen Auftrags der Schule}';

    protected $description = 'Ersten freigegebenen Stand des Berechtigungsmanifests einer Organisation festhalten (lokaler Betrieb)';

    public function handle(): int
    {
        if (! RoleMappings::enabled() || ! Schema::hasTable('access_manifest_releases') || ! SecurityLog::installed()) {
            $this->error('Nur im lokalen Betrieb mit eingeschalteter anpassbarer Zuordnung, ihren Tabellen und dem Sicherheitsprotokoll.');

            return self::FAILURE;
        }
        $organization = $this->argument('organisation');
        $reference = $this->option('auftrag');
        if (! is_string($reference) || trim($reference) === '') {
            $this->error('Bitte mit --auftrag die Geschäfts- oder Beschlussnummer des schriftlichen Auftrags der Schule angeben.');

            return self::FAILURE;
        }
        try {
            ManifestReleases::baseline(is_string($organization) ? $organization : '', $reference);
        } catch (MappingRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }
        $this->line('Stand des Manifests festgehalten und protokolliert.');

        return self::SUCCESS;
    }
}
