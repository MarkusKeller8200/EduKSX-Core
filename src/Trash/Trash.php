<?php

namespace EduKSX\Core\Trash;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Eloquent\BelongsToOrganization;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Retention\RetentionRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;

/**
 * Papierkorb mit Frist (DB-Standard B3, #657). Das Modul meldet seine Arten in `boot()` an:
 *
 *     Trash::register(new TrashedTerms);
 *
 *     $seite = Trash::page();                       // Liste über alle Arten, für die die Person das Recht hat
 *     Trash::restore('terms', $id);                 // nur die Administration, mit `eduksx.trash.restore_ability`
 *
 * - **Frist** an einer Stelle: `eduksx.trash.days` (`EDUKSX_TRASH_DAYS`), Vorgabe 30 Tage ab dem Löschen.
 * - **Ansehen und Wiederherstellen getrennt** (KONZEPT-ADMINSEITEN E4-8, #681): Ansehen darf, wer das Recht der Art hat. Wiederherstellen
 *   verlangt dazu das eigene Recht `eduksx.trash.restore_ability`, das keine andere Rolle erhält. Ohne diese Angabe geht es gar nicht.
 * - **Endgültig gelöscht** wird im gemeinsamen Löschlauf ({@see RetentionRun}): Jede Art ist dort eine Kategorie. Ohne
 *   `eduksx.retention.enabled` bleibt alles liegen; die Systemprüfung `trash` weist darauf hin.
 * - **Organisation:** Modelle mit `BelongsToOrganization` zeigen nur die laufende. Nennt die Tabelle eine Organisation, fehlt aber der
 *   Trait, bricht die Abfrage ab.
 *
 * @experimental
 */
final class Trash
{
    public const DEFAULT_DAYS = 30;

    public const PER_PAGE = 50;

    /** @var array<string, TrashKind> */
    private static array $kinds = [];

    public static function register(TrashKind $kind): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,50}$/D', $kind->key()) !== 1) {
            throw new InvalidArgumentException('Papierkorb: ungültiger Schlüssel einer Art (Kleinbuchstaben, Ziffern und _).');
        }
        if (! in_array(Trashable::class, class_uses_recursive($kind->model()), true)) {
            throw new InvalidArgumentException('Papierkorb: '.class_basename($kind->model()).' braucht den Trait Trashable.');
        }
        self::$kinds[$kind->key()] = $kind;
        RetentionRun::register(new TrashRetention($kind));
    }

    /** @return list<TrashKind> */
    public static function kinds(): array
    {
        return array_values(self::$kinds);
    }

    /** Tage im Papierkorb; eine ungültige Angabe gilt als Vorgabe, damit nichts zu früh verschwindet. */
    public static function days(): int
    {
        return self::validDays() ? (int) config('eduksx.trash.days') : self::DEFAULT_DAYS;
    }

    public static function validDays(): bool
    {
        $days = config('eduksx.trash.days');

        return (is_int($days) || is_string($days)) && preg_match('/^[1-9]\d{0,3}$/D', (string) $days) === 1;
    }

    /**
     * Einträge im Papierkorb, zuletzt gelöschte zuerst, nur Arten mit Recht.
     *
     * @param  string|null  $kind  nur diese Art; unbekannt oder ohne Recht: leer
     * @return array{entries: list<TrashEntry>, page: int, more: bool}
     */
    public static function page(?string $kind = null, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $need = $page * $perPage + 1;
        $found = $organizations = [];
        foreach (self::$kinds as $candidate) {
            if (($kind !== null && $candidate->key() !== $kind) || ! $candidate->allowed()) {
                continue;
            }
            $count = 0;
            foreach (self::query($candidate)->orderByDesc(self::column($candidate))->orderByDesc((new ($candidate->model()))->getKeyName())->lazy(200) as $entry) {
                if (! $candidate->allowedFor($entry)) {
                    continue;
                }
                $found[] = $item = self::entry($candidate, $entry);
                $organizations[$item->kind.'/'.$item->id] = $entry->getAttribute('organization_id');
                if (++$count >= $need) {
                    break;
                }
            }
        }
        usort($found, fn (TrashEntry $a, TrashEntry $b): int => [$b->deletedAt, $b->id] <=> [$a->deletedAt, $a->id]);

        return ['entries' => self::marked(array_slice($found, ($page - 1) * $perPage, $perPage), $organizations), 'page' => $page, 'more' => count($found) >= $need];
    }

    /**
     * Wiederherstellen. Unbekannte Art, fehlendes Recht und fehlender Eintrag geben dieselbe Antwort (404).
     *
     * @throws ModelNotFoundException<Model>
     * @throws ProblemException `processing_restricted`, solange die Bearbeitung eingeschränkt ist (B13 EB3)
     * @throws LogicException ohne `eduksx.trash.restore_ability`
     * @throws StaleModel der Eintrag wurde eben endgültig gelöscht oder schon wiederhergestellt
     */
    public static function restore(string $kind, string $id): Model
    {
        $known = self::$kinds[$kind] ?? null;
        $ability = self::restoreAbility() ?? throw new LogicException('Papierkorb: eduksx.trash.restore_ability fehlt; ohne dieses Recht stellt niemand etwas wieder her.');
        if ($known === null || ! Gate::allows($ability) || ! $known->allowed()) {
            throw new ModelNotFoundException;
        }

        if (self::restricted($known, $entry = self::find($known, $id))) {
            // ausserhalb der Transaktion: Der Eintrag im Protokoll soll die Abweisung überdauern
            ProcessingRestrictions::assertWritableFor((string) $entry->getAttribute('organization_id'), (string) $known->resource(), (string) $entry->getKey(), true, true);
        }

        return DB::transaction(function () use ($known, $id): Model {
            $entry = self::find($known, $id);
            if (self::restricted($known, $entry)) {
                throw ProcessingRestrictions::problem();
            }
            if (! method_exists($entry, 'restore') || ! $entry->restore()) {
                throw new LogicException('Papierkorb: Ein Ereignis des Modells hat das Wiederherstellen verhindert.');
            }

            return $entry;
        });
    }

    /** Recht der Administration zum Wiederherstellen (E4-8); null: nicht eingerichtet. */
    public static function restoreAbility(): ?string
    {
        $ability = config('eduksx.trash.restore_ability');

        return is_string($ability) && $ability !== '' ? $ability : null;
    }

    /** @throws ModelNotFoundException<Model> */
    private static function find(TrashKind $kind, string $id): Model
    {
        $query = self::query($kind);
        $model = $query->getModel();
        $entry = $model->resolveRouteBindingQuery($query, $id, $model->getKeyName())->first();   // ungültige UUID: ebenfalls 404

        return $entry instanceof Model && $kind->allowedFor($entry) ? $entry : throw new ModelNotFoundException;
    }

    /**
     * Eingeschränkte Bearbeitung vermerken (B13 EB4), je Art und Organisation mit einer Abfrage.
     *
     * @param  list<TrashEntry>  $entries
     * @param  array<string, mixed>  $organizations
     * @return list<TrashEntry>
     */
    private static function marked(array $entries, array $organizations): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $organization = $organizations[$entry->kind.'/'.$entry->id] ?? null;
            if (is_string($organization) && self::$kinds[$entry->kind]->resource() !== null) {
                $ids[$entry->kind][$organization][] = $entry->id;
            }
        }
        $restricted = [];
        foreach (ProcessingRestrictions::installed() ? $ids : [] as $kind => $byOrganization) {
            foreach ($byOrganization as $organization => $records) {
                foreach (ProcessingRestrictions::restricted((string) $organization, (string) self::$kinds[$kind]->resource(), $records) as $id) {
                    $restricted[$kind.'/'.strtolower($id)] = true;
                }
            }
        }

        return array_map(fn (TrashEntry $entry): TrashEntry => isset($restricted[$entry->kind.'/'.strtolower($entry->id)]) ? $entry->restrict() : $entry, $entries);
    }

    /** Ist die Bearbeitung dieses Datensatzes eingeschränkt (B13)? */
    private static function restricted(TrashKind $kind, Model $entry): bool
    {
        $resource = $kind->resource();
        $organization = $entry->getAttribute('organization_id');

        return $resource !== null && is_string($organization) && ProcessingRestrictions::installed() && ProcessingRestrictions::isRestricted($organization, $resource, (string) $entry->getKey());
    }

    /** @internal Tests */
    public static function reset(): void
    {
        self::$kinds = [];
    }

    /**
     * Abfrage über den Papierkorb einer Art, für die laufende Organisation.
     *
     * @return Builder<Model>
     *
     * @internal
     */
    public static function query(TrashKind $kind): Builder
    {
        $model = new ($kind->model());
        // auch ohne gemeldete Tabellenart: Sonst sähe eine Organisation die Einträge der anderen
        if (! self::perOrganization($kind) && (TableKinds::of($model->getTable()) === TableKind::Organization || $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'organization_id'))) {
            throw new LogicException('Papierkorb: '.class_basename($model).' gehört einer Organisation und braucht den Trait BelongsToOrganization.');
        }

        // wie onlyTrashed(), ohne den Umweg über das Makro
        return $model->newQuery()->withoutGlobalScope(SoftDeletingScope::class)->whereNotNull($model->qualifyColumn(self::column($kind)));
    }

    /** @internal */
    public static function perOrganization(TrashKind $kind): bool
    {
        return in_array(BelongsToOrganization::class, class_uses_recursive($kind->model()), true);
    }

    /** @internal */
    public static function column(TrashKind $kind): string
    {
        return self::columnOf(new ($kind->model()));
    }

    /** @internal Zeitpunkt, ab dem endgültig gelöscht wird */
    public static function purgeAt(Model $entry): CarbonImmutable
    {
        $deleted = $entry->getAttribute(self::columnOf($entry));
        if (! $deleted instanceof DateTimeInterface) {
            throw new LogicException('Papierkorb: Der Eintrag liegt nicht im Papierkorb.');
        }

        return CarbonImmutable::instance($deleted)->addDays(self::days());
    }

    private static function columnOf(Model $model): string
    {
        return method_exists($model, 'getDeletedAtColumn') ? (string) $model->getDeletedAtColumn() : 'deleted_at';
    }

    private static function entry(TrashKind $kind, Model $entry): TrashEntry
    {
        $organization = $entry->getAttribute('organization_id');
        if (is_string($organization) && OrganizationContext::current() !== null && strcasecmp($organization, OrganizationContext::current()) !== 0) {
            throw new LogicException('Papierkorb: Ein Eintrag gehört nicht der laufenden Organisation.');
        }
        $purge = self::purgeAt($entry);
        $by = $entry->getAttribute('deleted_by_id');

        return new TrashEntry($kind->key(), $kind->label(), (string) $entry->getKey(), $kind->title($entry), self::utc($purge->subDays(self::days())), $by === null ? null : (string) $by, self::utc($purge));
    }

    private static function utc(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
