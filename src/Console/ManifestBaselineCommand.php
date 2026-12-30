<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CommandProof;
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
    use ProvesCommand;

    protected $signature = 'eduksx:manifest-freigeben {organisation : ID der Organisation (UUID)}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Ersten freigegebenen Stand des Berechtigungsmanifests einer Organisation festhalten (lokaler Betrieb)';

    public function handle(): int
    {
        if (! RoleMappings::enabled() || ! Schema::hasTable('access_manifest_releases') || ! SecurityLog::installed()) {
            $this->error('Nur im lokalen Betrieb mit eingeschalteter anpassbarer Zuordnung, ihren Tabellen und dem Sicherheitsprotokoll.');

            return self::FAILURE;
        }
        $organization = $this->argument('organisation');
        $organization = is_string($organization) ? $organization : '';

        return $this->proven('access', 'manifest_baseline', fn (): int => $this->baseline($organization), $organization, null, [$organization, AccessManifest::fingerprint((array) config('eduksx.access', []))], two: true, setup: true);
    }

    private function baseline(string $organization): int
    {
        try {
            ManifestReleases::baseline($organization, $this->proofText('auftrag'));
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
