<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Rollen-Rechte-Matrix der eigenen Organisation als Nachweis erzeugen (docs/KONZEPT-ROLLEN.md R10; Etappe 2c,
 * #157). Die Matrix zeigt Rollen und Rechte, keine Personen.
 *
 *     $matrix = MatrixExport::create($organizationId, $wer);
 *     Download::table('xlsx', RoleMatrix::HEADER, RoleMatrix::table($matrix['rows']), 'rollen-rechte');
 *
 * Regeln:
 *
 * - Verlangt `access.matrix.export` für die ganze Organisation ({@see GrantAuthority}); gezeigt wird nur die eigene
 *   Organisation.
 * - Grundlage ist, was jetzt gilt: der freigegebene Stand des Manifests ({@see ManifestReleases}), die
 *   veröffentlichte Zuordnung ({@see RoleMappings}) und die eigenen Rollen ({@see CustomRoles}).
 * - Jeder Export steht im Sicherheitsprotokoll, mit der Version der Zuordnung und dem Fingerabdruck des Manifests.
 *
 * Nur im lokalen Betrieb; mit Ident erzeugt Ident die Matrix über alle Module.
 *
 * @experimental
 */
final class MatrixExport
{
    /**
     * @return array{organization_id: string, module: string, generated_at: string, mapping_version: int, manifest: string, rows: list<array{function_role: string, base: string|null, state: string, module_roles: list<string>, abilities: list<array{key: string, label: string, origin: string, protection: string, sensitive: bool, approval: bool, step_up: bool}>}>}
     *
     * @throws MappingRefused
     */
    public static function create(string $organizationId, string $by): array
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Matrix: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; mit Ident erzeugt Ident die Matrix.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Matrix: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll gibt es keinen Export (E33).');
        }
        if (! Str::isUuid($organizationId) || $by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1) {
            throw new MappingRefused(['Organisation oder handelndes Konto fehlt.']);
        }
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $by): array {
            $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
            if (GrantAuthority::problems(AccessAdministration::MATRIX_EXPORT, Assignments::effective($organizationId, $by), $whole, Module::key()) !== []) {
                throw new MappingRefused(['Für diesen Schritt fehlt das Recht oder die Befugnis für die ganze Organisation (R26).']);
            }
            $mapped = RoleMappings::manifest($organizationId);
            $manifest = ManifestReleases::effective($organizationId);
            $manifest['function_roles'] = $mapped['function_roles'] ?? [];
            $manifest[CustomRole::MANIFEST_KEY] = $mapped[CustomRole::MANIFEST_KEY] ?? [];
            $enabled = RoleMappings::enabled();
            $matrix = [
                'organization_id' => $organizationId,
                'module' => Module::key(),
                'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
                'mapping_version' => $enabled ? RoleMappings::version($organizationId) : 0,
                'manifest' => AccessManifest::fingerprint($manifest),
                'rows' => RoleMatrix::rows($manifest, $enabled ? RoleMappings::current($organizationId) : []),
            ];
            SecurityLog::record('access.matrix.exported', $organizationId,
                ['mapping_version' => $matrix['mapping_version'], 'manifest' => $matrix['manifest'], ...(Str::isUuid($by) ? [] : ['by' => $by])], null,
                new Actor('user', Str::isUuid($by) ? $by : null));

            return $matrix;
        });
    }
}
