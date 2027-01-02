<?php

namespace EduKSX\Core\Reference;

use Illuminate\Support\Facades\DB;

/**
 * Referenzlisten als Tabellen (#676, DB-Standard E4a): Länder, Sprachen, Kantone, Gemeinden, Ortschaften mit PLZ. Inhalt aus
 * dem Datenpaket der Suite ({@see ReferencePackage}); eigene Einträge und die Aktivierung führt das Modul (Recht `reference.write`).
 *
 * @experimental seit #676
 */
final class ReferenceLists
{
    public const STATES = 'reference_entry_states';

    public const RELEASES = 'reference_releases';

    /**
     * Liste (zugleich Tabelle) → Spalte des amtlichen Codes, weitere Felder (Feld → Pflicht) und Verweise
     * (Feld im Paket → [Spalte, Liste, Pflicht]). Reihenfolge: Eine Liste verweist nur auf frühere.
     */
    public const LISTS = [
        'countries' => ['code' => 'iso_code', 'fields' => ['nationality_name' => false], 'references' => []],
        'languages' => ['code' => 'iso_code', 'fields' => [], 'references' => []],
        'cantons' => ['code' => 'code', 'fields' => [], 'references' => ['country' => ['country_id', 'countries', true]]],
        'municipalities' => ['code' => 'bfs_number', 'fields' => [], 'references' => ['canton' => ['canton_id', 'cantons', true]]],
        'localities' => ['code' => 'code', 'fields' => ['postal_code' => true], 'references' => [
            'country' => ['country_id', 'countries', true], 'municipality' => ['municipality_id', 'municipalities', false],
        ]],
    ];

    /**
     * Eigene Einträge einer Organisation, zu denen es inzwischen einen gleichnamigen mitgelieferten gibt (Ortschaften: gleiche
     * PLZ und gleiches Land). Nur ein Vorschlag: Die Schule entscheidet und setzt `successor_id` selbst.
     *
     * @return list<array{list: string, entry_id: int, code: string, successor_id: int, successor_code: string}>
     */
    public static function suggestions(string $organizationId): array
    {
        $found = [];
        foreach (array_keys(self::LISTS) as $list) {
            array_push($found, ...self::matches($list, $organizationId));
        }

        return $found;
    }

    /**
     * @return list<array{list: string, entry_id: int, code: string, successor_id: int, successor_code: string}>
     *
     * @internal für den Bericht ({@see ReferencePackage}): ohne Organisation über alle
     */
    public static function matches(string $list, ?string $organizationId = null): array
    {
        $code = self::LISTS[$list]['code'];
        $same = array_filter(['postal_code', 'country_id'], fn (string $column): bool => $column === 'postal_code'
            ? isset(self::LISTS[$list]['fields'][$column]) : isset(self::LISTS[$list]['references']['country']));
        $key = function (object $row) use ($same): string {
            $values = (array) $row;

            return implode('|', [mb_strtolower(trim((string) $values['name'])), ...array_map(fn (string $c): string => (string) $values[$c], $same)]);
        };
        $own = DB::table($list)->where('entry_source', 'own')->whereNull('successor_id')
            ->when($organizationId !== null, fn ($q) => $q->where('organization_id', $organizationId))->orderBy('id')->get(['id', $code, 'name', ...$same]);
        if ($own->isEmpty()) {
            return [];
        }
        $delivered = DB::table($list)->where('entry_source', 'delivered')->whereNull('valid_until')->orderByDesc('id')->get(['id', $code, 'name', ...$same])->keyBy($key);
        $found = [];
        foreach ($own as $row) {
            $match = $delivered->get($key($row));
            if ($match !== null) {
                $found[] = ['list' => $list, 'entry_id' => (int) $row->id, 'code' => (string) $row->{$code},
                    'successor_id' => (int) $match->id, 'successor_code' => (string) $match->{$code}];
            }
        }

        return $found;
    }
}
