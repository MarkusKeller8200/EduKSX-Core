<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use stdClass;
use Throwable;

/**
 * Sperrfrist des Schulpräsidiums (docs/KONZEPT-ROLLEN.md E84 h, F87 b, E101, F100; #330, #340): Wurde das Recht für
 * die eingeschränkte Bearbeitung in den letzten Tagen einer Person entzogen, gesperrt oder durch eine Änderung der
 * Konfiguration genommen? Im Zweifel ja.
 *
 * Erkannt wird ein Entzug
 *
 * - über die Zuweisung: beendet, abgelaufen (`valid_until`) oder gesperrt;
 * - über die Zuordnung: abgelöste Versionen und die Vorlage vor der ersten Version ({@see RoleMappings::formerContents()});
 * - über die Freigabe des Manifests: abgelöste Stände, je mit der Vorlage des Stands und der jeweils geltenden
 *   Zuordnung ({@see ManifestReleases::formerSnapshots()});
 * - durch einen Wechsel des Schalters `eduksx.access_mappings.enabled` oder eine Änderung des Manifests bei den Rechten
 *   für die eingeschränkte Bearbeitung (Modul-Update, R29). Beides ist Konfiguration ohne Zeitstempel: Der tägliche Lauf
 *   und jede Bestätigung beobachten den Stand ({@see observe()}); als Zeitpunkt gilt die erste Beobachtung danach.
 *
 * Eigene Rollen brauchen keinen eigenen Weg: Das Recht ist nie vererbbar (E84 b), Elternrolle und zurückgehaltene
 * Elternrollen ändern es nicht; Archivieren verlangt eine Zuordnung ohne die Rolle und keine offene Zuweisung, die
 * Migration beendet die alte Zuweisung.
 *
 * @internal
 */
final class RestrictionWithdrawals
{
    public const WATCH = 'processing_restriction_watch';

    /** Gründe für die Ablehnung im Sicherheitsprotokoll (feste Liste, nie Konten oder Rollen). */
    public const WITHDRAWN = 'withdrawn';

    public const CONFIGURATION = 'configuration_changed';

    public const UNOBSERVED = 'unobserved';

    private const KEY = 'module';

    /**
     * Grund, aus dem der Weg über das Schulpräsidium gesperrt ist; null, wenn keiner.
     *
     * @param  list<string>  $roles  Funktionsrollen, die das Recht heute geben
     */
    public static function reason(string $organizationId, string $right, array $roles, string $since): ?string
    {
        $watch = self::observe();
        if ($watch === null) {
            return self::UNOBSERVED;   // im Zweifel gesperrt (A4)
        }
        foreach ([$watch->mappings_switched_at, $watch->restrict_changed_at] as $changed) {
            if ($changed !== null && self::time($changed) >= $since) {
                return self::CONFIGURATION;
            }
        }
        $lost = array_values(array_diff(self::formerRoles($organizationId, $right, $since), $roles));
        if ($lost !== [] && Assignments::holders($organizationId, $lost) !== []) {
            return self::WITHDRAWN;
        }
        $all = [...$roles, ...$lost];
        if ($all === []) {
            return null;
        }
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $ended = DB::table('access_assignments')->where('organization_id', $organizationId)->whereIn('function_role', $all)
            ->where(fn ($q) => $q->where('ended_at', '>=', $since)
                ->orWhere('dormant_at', '>=', $since)
                ->orWhere(fn ($q) => $q->where('state', Assignments::SUSPENDED)->where('updated_at', '>=', $since))
                ->orWhere(fn ($q) => $q->whereIn('state', [Assignments::ACTIVE, Assignments::SUSPENDED])->where('valid_until', '>=', $since)->where('valid_until', '<=', $now)))
            ->exists();

        return $ended ? self::WITHDRAWN : null;
    }

    /**
     * Stand von Schalter und Manifest festhalten (täglich und bei jeder Bestätigung). Gibt die Zeile zurück; null,
     * wenn die Tabelle fehlt oder nicht geschrieben werden kann (dann gilt der Weg als gesperrt).
     *
     * @param  bool  $report  fehlende Tabelle im Log melden (täglicher Lauf)
     */
    public static function observe(bool $report = false): ?stdClass
    {
        try {
            if (! Schema::hasTable(self::WATCH)) {
                if ($report) {
                    Log::warning('Eingeschränkte Bearbeitung: Tabelle processing_restriction_watch fehlt (Migrationen eduksx-processing-restriction-migrations veröffentlichen); der Weg über das Schulpräsidium bleibt gesperrt.');
                }

                return null;
            }
            $enabled = config('eduksx.access_mappings.enabled') === true;
            $fingerprint = self::fingerprint(ManifestRelease::snapshot(self::manifest()));

            return DB::transaction(function () use ($enabled, $fingerprint): ?stdClass {
                $now = CarbonImmutable::now('UTC')->toDateTimeString();
                $row = DB::table(self::WATCH)->where('key', self::KEY)->lockForUpdate()->first();
                if ($row === null) {
                    // erste Beobachtung: Hinweise auf einen Wechsel in den letzten Tagen zählen als Wechsel (A3);
                    // kommt eine zweite gleichzeitig, gilt die erste
                    $changed = self::hinted($enabled, $fingerprint) ? $now : null;
                    DB::table(self::WATCH)->insertOrIgnore([
                        'key' => self::KEY, 'mappings_enabled' => $enabled, 'mappings_switched_at' => $changed,
                        'restrict_fingerprint' => $fingerprint, 'restrict_changed_at' => $changed, 'observed_at' => $now,
                    ]);
                } else {
                    $update = ['observed_at' => $now];
                    if ((bool) $row->mappings_enabled !== $enabled) {
                        $update += ['mappings_enabled' => $enabled, 'mappings_switched_at' => $now];
                    }
                    if ((string) $row->restrict_fingerprint !== $fingerprint) {
                        $update += ['restrict_fingerprint' => $fingerprint, 'restrict_changed_at' => $now];
                    }
                    DB::table(self::WATCH)->where('key', self::KEY)->update($update);
                }

                return DB::table(self::WATCH)->where('key', self::KEY)->first();
            });
        } catch (Throwable $e) {
            Log::warning('Eingeschränkte Bearbeitung: Beobachtung von Schalter und Manifest fehlgeschlagen; der Weg über das Schulpräsidium bleibt gesperrt.', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * Funktionsrollen, die das Recht in den letzten Tagen nach einer inzwischen abgelösten Zuordnung oder einem
     * abgelösten Stand des Manifests gaben (Obermenge: im Zweifel mehr).
     *
     * @return list<string>
     */
    private static function formerRoles(string $organizationId, string $right, string $since): array
    {
        $roles = [];
        foreach (RoleMappings::formerManifests($organizationId, $since) as $former) {
            $roles = [...$roles, ...self::rolesWith($former, $right)];
        }
        $snapshots = ManifestReleases::formerSnapshots($organizationId, $since);
        if ($snapshots !== []) {
            $contents = [RoleMappings::current($organizationId), ...RoleMappings::formerContents($organizationId, $since)];
            foreach ($snapshots as $snapshot) {
                foreach ($contents as $content) {
                    $roles = [...$roles, ...self::snapshotRoles($snapshot, $content, $right)];
                }
            }
        }

        return array_values(array_unique($roles));
    }

    /**
     * Funktionsrollen, die nach diesem Manifest das Recht geben.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function rolesWith(array $manifest, string $right): array
    {
        $mapping = RoleMapping::effective($manifest, []);
        $roles = [];
        foreach (array_keys($mapping) as $role) {
            if (in_array($right, RoleMapping::abilities($manifest, $mapping, $role), true)) {
                $roles[] = (string) $role;
            }
        }

        return $roles;
    }

    /**
     * Funktionsrollen, die nach einem Stand des Manifests (Modulrollen und Vorlage, wie sie bei der Freigabe galten)
     * und dieser Anpassung der Zuordnung das Recht gaben. Das Recht ist nie vererbbar: Nur die eigenen Modulrollen
     * zählen. Ein Stand ohne Vorlage nimmt die Vorlage des Manifests.
     *
     * @param  array<array-key, mixed>  $snapshot
     * @param  array<string, list<string>>  $content
     * @return list<string>
     */
    private static function snapshotRoles(array $snapshot, array $content, string $right): array
    {
        $mapping = [];
        $template = $snapshot[ManifestRelease::TEMPLATE] ?? null;
        if (is_array($template)) {
            foreach (array_keys($template) as $pair) {
                $at = strpos((string) $pair, '/');
                if ($at !== false) {
                    $mapping[substr((string) $pair, 0, $at)][] = substr((string) $pair, $at + 1);
                }
            }
        } else {
            $mapping = RoleMapping::effective(self::manifest(), []);
        }
        foreach ($content as $role => $moduleRoles) {
            $mapping[(string) $role] = $moduleRoles;
        }
        $roles = [];
        foreach ($mapping as $role => $moduleRoles) {
            foreach ($moduleRoles as $moduleRole) {
                $abilities = $snapshot[$moduleRole] ?? null;
                if (is_array($abilities) && array_key_exists($right, $abilities)) {
                    $roles[] = (string) $role;
                    break;
                }
            }
        }

        return $roles;
    }

    /**
     * Fingerabdruck der Rechte für die eingeschränkte Bearbeitung in einem Stand: Modulrollen mit diesen Rechten (mit
     * Fingerabdruck der Eigenschaften) und die Einträge der Vorlage, die auf diese Modulrollen zeigen.
     *
     * @param  array<array-key, mixed>  $snapshot  {@see ManifestRelease::snapshot()}
     */
    private static function fingerprint(array $snapshot): string
    {
        $roles = [];
        foreach ($snapshot as $role => $abilities) {
            if (str_starts_with((string) $role, '@') || ! is_array($abilities)) {
                continue;
            }
            foreach ($abilities as $ability => $fingerprint) {
                if (AccessManifest::restrictsProcessing((string) $ability)) {
                    $roles[(string) $role][(string) $ability] = $fingerprint;
                }
            }
        }
        ksort($roles);
        $template = [];
        $pairs = $snapshot[ManifestRelease::TEMPLATE] ?? null;
        foreach (is_array($pairs) ? array_keys($pairs) : [] as $pair) {
            $at = strpos((string) $pair, '/');
            if ($at !== false && isset($roles[substr((string) $pair, $at + 1)])) {
                $template[] = (string) $pair;
            }
        }
        sort($template);

        return hash('sha256', json_encode(['roles' => $roles, 'template' => is_array($pairs) ? $template : null], JSON_THROW_ON_ERROR));
    }

    /**
     * Hinweise bei der ersten Beobachtung (A3): ausgeschaltet, aber Zuordnung oder Freigabe vorhanden; eingeschaltet
     * und ein Stand jünger als die Sperrfrist; oder ein aktiver Stand weicht bei den Rechten für die eingeschränkte
     * Bearbeitung vom Manifest ab.
     */
    private static function hinted(bool $enabled, string $fingerprint): bool
    {
        $mappings = Schema::hasTable('access_mappings');
        $releases = Schema::hasTable('access_manifest_releases');
        if (! $enabled) {
            return ($mappings && DB::table('access_mappings')->whereIn('state', [RoleMappings::PUBLISHED, RoleMappings::SUPERSEDED])->exists())
                || ($releases && DB::table('access_manifest_releases')->exists());
        }
        if (! $releases) {
            return false;
        }
        $since = CarbonImmutable::now('UTC')->subDays(ProcessingRestrictions::AUTHORITY_BLOCK_DAYS)->toDateTimeString();
        // aktiv seit der Bestätigung, sonst seit dem Anlegen
        if (DB::table('access_manifest_releases')->where('state', ManifestReleases::ACTIVE)->where(DB::raw('coalesce(decided_at, created_at)'), '>=', $since)->exists()) {
            return true;
        }
        foreach (DB::table('access_manifest_releases')->where('state', ManifestReleases::ACTIVE)->pluck('snapshot') as $snapshot) {
            $decoded = is_string($snapshot) ? json_decode($snapshot, true) : null;
            if (! is_array($decoded) || self::fingerprint($decoded) !== $fingerprint) {
                return true;
            }
        }

        return false;
    }

    /** @return array<array-key, mixed> */
    private static function manifest(): array
    {
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }

    private static function time(mixed $value): string
    {
        return CarbonImmutable::parse((string) $value, 'UTC')->toDateTimeString();
    }
}
