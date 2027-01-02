<?php

namespace EduKSX\Core\Reference;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use JsonException;

/**
 * Datenpaket der Referenzlisten einlesen (#676, KONZEPT-SELBSTHOSTING §4.2a): eine JSON-Datei nach {@see FORMAT}, erstellt von der
 * Suite. Alles in einer Transaktion; mehrfaches Einlesen ändert nichts.
 *
 * - Geändert werden nur mitgelieferte Einträge. Eigene Einträge und die Aktivierung je Organisation bleiben.
 * - Gelöscht wird nichts: Was im Paket fehlt, endet mit dem Datum der Quelle.
 * - Ein älteres Paket als das zuletzt eingelesene wird je Liste übergangen: Das Image bringt den Stand seines Baus mit, auch
 *   wenn der Update-Dienst schon einen neueren geliefert hat.
 * - Geprüft wird hier die Prüfsumme. Die Signatur prüft der Update-Dienst vor dem Auftrag, wie bei einem Image.
 *
 * @experimental seit #676
 */
final class ReferencePackage
{
    public const FORMAT = 'eduksx-reference/1';

    private const MAX_BYTES = 50_000_000;

    /**
     * @param  string  $sha256  erwartete Prüfsumme der Datei
     * @return array<string, array{added: list<string>, changed: list<string>, ended: list<string>, suggestions: int, skipped: bool}> Bericht je Liste
     *
     * @throws ReferencePackageInvalid das Paket ist beschädigt oder widersprüchlich; der alte Stand bleibt
     */
    public static function import(string $path, string $sha256): array
    {
        if (! is_file($path) || (int) filesize($path) > self::MAX_BYTES || ($content = @file_get_contents($path)) === false) {
            throw new ReferencePackageInvalid('Das Datenpaket fehlt, ist nicht lesbar oder zu gross.');
        }
        $hash = hash('sha256', $content);
        if (! hash_equals($hash, strtolower(trim($sha256)))) {
            throw new ReferencePackageInvalid('Die Prüfsumme des Datenpakets stimmt nicht.');
        }
        try {
            $package = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ReferencePackageInvalid('Das Datenpaket ist kein gültiges JSON.');
        }
        $version = self::check($package);

        return DB::transaction(function () use ($package, $version, $hash): array {
            $reports = [];
            foreach (array_keys(ReferenceLists::LISTS) as $list) {
                if (isset($package['lists'][$list])) {
                    $reports[$list] = self::importList($list, $package['lists'][$list], $version, $hash);
                }
            }

            return $reports;
        });
    }

    /** @return string Version des Pakets (Jahr.Monat) */
    private static function check(mixed $package): string
    {
        if (! is_array($package) || ($package['format'] ?? null) !== self::FORMAT) {
            throw new ReferencePackageInvalid('Unbekanntes Format, erwartet «'.self::FORMAT.'».');
        }
        $version = $package['version'] ?? null;
        if (! is_string($version) || preg_match('/^\d{4}\.(0[1-9]|1[0-2])$/D', $version) !== 1) {
            throw new ReferencePackageInvalid('Die Version des Pakets fehlt oder hat nicht die Form Jahr.Monat.');
        }
        $lists = $package['lists'] ?? null;
        if (! is_array($lists) || $lists === []) {
            throw new ReferencePackageInvalid('Das Datenpaket enthält keine Liste.');
        }
        if (($unknown = array_diff(array_keys($lists), array_keys(ReferenceLists::LISTS))) !== []) {
            throw new ReferencePackageInvalid('Unbekannte Liste: '.implode(', ', $unknown).'.');
        }
        foreach ($lists as $list => $data) {
            $head = Validator::make(is_array($data) ? $data : [], [
                'source' => ['required', 'string', 'max:200'], 'version' => ['required', 'string', 'max:100'],
                'published_on' => ['required', 'date_format:Y-m-d'], 'entries' => ['required', 'list'],
            ]);
            if ($head->fails()) {
                throw new ReferencePackageInvalid("Liste «{$list}»: ".$head->errors()->first());
            }
            self::checkEntries((string) $list, $data['entries']);
        }

        return $version;
    }

    /** @param  list<mixed>  $entries */
    private static function checkEntries(string $list, array $entries): void
    {
        $definition = ReferenceLists::LISTS[$list];
        $date = fn (mixed $value): bool => $value === null || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)));
        $text = fn (mixed $value, int $max): bool => is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max;
        $seen = [];
        foreach ($entries as $position => $entry) {
            $code = is_array($entry) ? ($entry['code'] ?? null) : null;
            // eigene Einträge tragen «x-» (E4a); ein Paket darf diesen Bereich nie belegen
            $valid = is_string($code) && preg_match('/^(?![xX]-)[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $code) === 1 && ! isset($seen[$code])
                && $text($entry['name'] ?? null, 200) && is_bool($entry['active'] ?? true)
                && $date($entry['valid_from'] ?? null) && $date($entry['valid_until'] ?? null)
                && (! isset($entry['valid_from'], $entry['valid_until']) || $entry['valid_from'] <= $entry['valid_until'])
                && (! isset($entry['successor']) || (is_string($entry['successor']) && $entry['successor'] !== $code));
            foreach ($definition['fields'] as $field => $required) {
                $valid = $valid && (isset($entry[$field]) ? $text($entry[$field], $field === 'postal_code' ? 20 : 200) : ! $required);
            }
            foreach ($definition['references'] as $field => [, , $required]) {
                $valid = $valid && (isset($entry[$field]) ? is_string($entry[$field]) : ! $required);
            }
            if (! $valid) {
                throw new ReferencePackageInvalid("Liste «{$list}», Eintrag ".($position + 1).': ungültige Angabe oder doppelter Code.');
            }
            $seen[$code] = true;
        }
    }

    /**
     * @param  array{source: string, version: string, published_on: string, entries: list<array<string, mixed>>}  $data
     * @return array{added: list<string>, changed: list<string>, ended: list<string>, suggestions: int, skipped: bool}
     */
    private static function importList(string $list, array $data, string $version, string $hash): array
    {
        $latest = DB::table(ReferenceLists::RELEASES)->where('list_key', $list)->max('package_version');
        $report = ['added' => [], 'changed' => [], 'ended' => [], 'suggestions' => 0, 'skipped' => is_string($latest) && $latest > $version];
        if ($report['skipped']) {
            return $report;
        }
        $code = ReferenceLists::LISTS[$list]['code'];
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $current = self::delivered($list);
        $target = $others = [];
        foreach (ReferenceLists::LISTS[$list]['references'] as [, $other]) {
            $others[$other] = self::ids($other);
        }
        foreach ($data['entries'] as $entry) {
            $target[$entry['code']] = self::columns($list, $entry, $others);
        }

        $new = array_diff_key($target, $current);
        foreach (array_chunk($new, 200, true) as $chunk) {
            DB::table($list)->insert(array_values(array_map(fn (array $row): array => [...$row, 'entry_source' => 'delivered', 'created_at' => $now, 'updated_at' => $now], $chunk)));
        }
        $report['added'] = array_map(strval(...), array_keys($new));

        // erst jetzt haben alle Einträge eine ID: Ein Nachfolger darf im selben Paket neu sein
        $ids = self::ids($list);
        foreach ($data['entries'] as $entry) {
            $successor = null;
            if (isset($entry['successor'])) {
                $successor = $ids[$entry['successor']] ?? throw new ReferencePackageInvalid("Liste «{$list}»: Nachfolger «{$entry['successor']}» fehlt.");
            }
            $before = $current[$entry['code']] ?? null;
            $row = [...$target[$entry['code']], 'successor_id' => $successor];
            $changes = $before === null ? array_filter(['successor_id' => $successor]) : array_filter($row, fn (mixed $value, string $column): bool => $value !== $before[$column], ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                continue;
            }
            DB::table($list)->where('id', $ids[$entry['code']])->where('entry_source', 'delivered')->update([...$changes, 'updated_at' => $now]);
            if ($before !== null) {
                $report[$before['valid_until'] === null && $row['valid_until'] !== null ? 'ended' : 'changed'][] = (string) $entry['code'];
            }
        }
        // im Paket nicht mehr enthalten: endet mit dem Datum der Quelle, bleibt aber lesbar
        foreach (array_diff_key($current, $target) as $missing => $before) {
            if ($before['valid_until'] === null) {
                DB::table($list)->where('id', $ids[$missing])->where('entry_source', 'delivered')
                    ->update(['valid_until' => max($data['published_on'], (string) $before['valid_from']), 'updated_at' => $now]);
                $report['ended'][] = (string) $missing;
            }
        }

        $report['suggestions'] = count(ReferenceLists::matches($list));
        $unchanged = $report['added'] === [] && $report['changed'] === [] && $report['ended'] === [];
        if ($latest !== $version || ! $unchanged) {
            DB::table(ReferenceLists::RELEASES)->insert(['list_key' => $list, 'source' => $data['source'], 'version' => $data['version'],
                'published_on' => $data['published_on'], 'package_version' => $version, 'package_hash' => $hash, 'imported_at' => $now,
                'report' => json_encode(array_diff_key($report, ['skipped' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, array<int|string, int>>  $others  Liste → Code → ID
     * @return array<string, mixed>
     */
    private static function columns(string $list, array $entry, array $others): array
    {
        $definition = ReferenceLists::LISTS[$list];
        $row = [$definition['code'] => $entry['code'], 'name' => $entry['name'], 'is_active' => $entry['active'] ?? true,
            'valid_from' => $entry['valid_from'] ?? null, 'valid_until' => $entry['valid_until'] ?? null];
        foreach (array_keys($definition['fields']) as $field) {
            $row[$field] = $entry[$field] ?? null;
        }
        foreach ($definition['references'] as $field => [$column, $other]) {
            $row[$column] = isset($entry[$field]) ? ($others[$other][$entry[$field]]
                ?? throw new ReferencePackageInvalid("Liste «{$list}», Eintrag «{$entry['code']}»: «{$entry[$field]}» fehlt in «{$other}».")) : null;
        }

        return $row;
    }

    /**
     * Mitgelieferte Einträge nach Code, in den Formen des Pakets (Datum Y-m-d, boolean).
     *
     * @return array<int|string, array<string, mixed>>
     */
    private static function delivered(string $list): array
    {
        $definition = ReferenceLists::LISTS[$list];
        $references = array_column($definition['references'], 0);
        $columns = [$definition['code'], 'name', 'is_active', 'valid_from', 'valid_until', 'successor_id', ...array_keys($definition['fields']), ...$references];
        $rows = [];
        foreach (DB::table($list)->where('entry_source', 'delivered')->get($columns) as $row) {
            $row = (array) $row;
            $row['is_active'] = (bool) $row['is_active'];
            foreach (['successor_id', ...$references] as $column) {
                $row[$column] = $row[$column] === null ? null : (int) $row[$column];
            }
            $rows[(string) $row[$definition['code']]] = $row;
        }

        return $rows;
    }

    /** @return array<int|string, int> Code → ID der mitgelieferten Einträge */
    private static function ids(string $list): array
    {
        return DB::table($list)->where('entry_source', 'delivered')->pluck('id', ReferenceLists::LISTS[$list]['code'])->map(fn (mixed $id): int => (int) $id)->all();
    }
}
