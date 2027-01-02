<?php

namespace EduKSX\Core\Archive;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * «Anbieten, dann löschen» als Baustein (DB-Standard B3, DB-E20; KONZEPT-DATENSCHUTZ-ZH §5, #62). Module mit
 * Geschäftsunterlagen öffentlicher Organe löschen nach Ablauf der Frist nicht direkt:
 *
 * 1. Die Löschroutine des Moduls ruft `offer()` mit den betroffenen IDs und einem ArchivePackage (PDF/A + CSV) auf;
 *    Core legt das Paket mit Verzeichnis und Prüfsummen ab und das Angebot an. IDs in offenen Angeboten
 *    (`pendingIds()`) überspringt die Löschroutine.
 * 2. Die Schule bestätigt «übernommen» oder «nicht archivwürdig» (`decide()`); erst dann ruft Core die Löschung des
 *    Moduls auf (`deleteUsing()`, dort auch der Eintrag ins Löschregister) und entfernt das Paket.
 * 3. Ohne Antwort erinnert Core nach `reminder_days` (90) erneut (`remindDue()`, Befehl `eduksx:archivangebote`);
 *    gelöscht wird nie stillschweigend.
 *
 * Jeder Schritt steht im Sicherheitsprotokoll (nur IDs, Art, Anzahl) und löst ArchiveOfferChanged aus.
 * Fristen und Zuständigkeit je Unterlagenart: ZU PRÜFEN (#22, Architektur).
 *
 * @experimental
 */
final class ArchiveOffers
{
    /** @var array<string, Closure(list<string>, ArchiveOffer): void> */
    private static array $deleters = [];

    /** @var array<string, Closure(Authenticatable, list<string>, ArchiveOffer): bool> */
    private static array $readers = [];

    /**
     * Löschung des Moduls für eine Unterlagenart, aufgerufen nach dem Entscheid der Schule (in der Transaktion).
     * Zwischen Angebot und Entscheid vergehen Monate: Das Modul prüft hier nochmals, ob die Bearbeitung eines Datensatzes inzwischen eingeschränkt
     * ist (`ProcessingRestrictions::assertWritableFor()`), und bricht dann ab.
     *
     * @param  (Closure(list<string>, ArchiveOffer): void)|null  $deleter
     */
    public static function deleteUsing(string $kind, ?Closure $deleter): void
    {
        if ($deleter === null) {
            unset(self::$deleters[$kind]);

            return;
        }
        self::$deleters[$kind] = $deleter;
    }

    /**
     * Leserecht am Original (KONZEPT-ADMINSEITEN E4-7, #681): Darf diese Person **alle** genannten Unterlagen lesen? Ohne Anmeldung der Art
     * zeigt die Seite «Archivangebote» das Angebot niemandem.
     *
     * @param  (Closure(Authenticatable, list<string>, ArchiveOffer): bool)|null  $allowed
     */
    public static function readUsing(string $kind, ?Closure $allowed): void
    {
        if ($allowed === null) {
            unset(self::$readers[$kind]);

            return;
        }
        self::$readers[$kind] = $allowed;
    }

    /**
     * @return list<string> Arten mit offenen Angeboten, zu denen das Leserecht nicht angemeldet ist
     *
     * @internal
     */
    public static function unreadableKinds(): array
    {
        return array_values(array_diff(ArchiveOffer::query()->where('status', 'offered')->distinct()->orderBy('kind')->pluck('kind')->map(strval(...))->all(), array_keys(self::$readers)));
    }

    public static function readable(ArchiveOffer $offer, Authenticatable $by): bool
    {
        $allowed = self::$readers[$offer->kind] ?? null;

        return $allowed !== null && $allowed($by, $offer->subject_ids, $offer) === true;
    }

    public static function reminderDays(): int
    {
        return max(1, (int) config('eduksx.archive_offers.reminder_days', 90));
    }

    /**
     * Unterlagen anbieten statt löschen.
     *
     * @param  list<string|int>  $ids
     */
    public function offer(string $kind, string $subjectType, array $ids, ArchivePackage $package, ?string $organizationId = null, ?string $actorId = null): ArchiveOffer
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,59}$/', $kind) !== 1) {
            throw new InvalidArgumentException("Ungültige Unterlagenart «{$kind}».");
        }
        if (! isset(self::$deleters[$kind])) {
            throw new RuntimeException("Für «{$kind}» ist keine Löschung registriert (ArchiveOffers::deleteUsing).");
        }
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if ($ids === [] || $package->files() === []) {
            throw new InvalidArgumentException('Archivangebot ohne Unterlagen.');
        }

        $offer = new ArchiveOffer;
        $offer->id = (string) Str::uuid7();
        $path = trim((string) config('eduksx.archive_offers.path', 'archive-offers'), '/').'/'.$offer->id;
        [$checksum, $count] = $this->writePackage($path, $package);

        $now = Carbon::now();
        $offer->forceFill([
            'organization_id' => $organizationId,
            'kind' => $kind,
            'subject_type' => $subjectType,
            'subject_ids' => $ids,
            'package_path' => $path,
            'package_checksum' => $checksum,
            'file_count' => $count,
            'offered_at' => $now,
            'created_by_id' => $actorId,
            'updated_by_id' => $actorId,
        ]);
        try {
            $offer->save();
        } catch (\Throwable $e) {
            $this->disk()->deleteDirectory($path);
            throw $e;
        }

        $this->log('archive.offered', $offer, $actorId, ['count' => count($ids), 'files' => $count]);
        ArchiveOfferChanged::dispatch($offer, 'offered');

        return $offer;
    }

    /**
     * Entscheid der Schule: `taken_over` (übernommen) oder `not_archival` (nicht archivwürdig). Danach löscht das
     * Modul die Unterlagen und Core das Paket.
     */
    public function decide(ArchiveOffer $offer, string $decision, string $actorId, ?string $note = null): ArchiveOffer
    {
        if (! in_array($decision, ['taken_over', 'not_archival'], true)) {
            throw new InvalidArgumentException("Unbekannter Entscheid «{$decision}».");
        }
        $deleter = self::$deleters[$offer->kind] ?? throw new RuntimeException("Für «{$offer->kind}» ist keine Löschung registriert.");

        $path = null;
        $decided = DB::transaction(function () use ($offer, $decision, $actorId, $note, $deleter, &$path): ArchiveOffer {
            /** @var ArchiveOffer $locked */
            $locked = ArchiveOffer::query()->lockForUpdate()->findOrFail($offer->id);
            if (! $locked->isOpen()) {
                throw new RuntimeException('Das Archivangebot ist bereits entschieden.');
            }
            $now = Carbon::now();
            $locked->forceFill([
                'status' => $decision,
                'decided_by_id' => $actorId,
                'decided_at' => $now,
                'decision_note' => $note !== null ? Str::limit($note, 197) : null,
                'updated_by_id' => $actorId,
            ])->save();

            $path = $locked->package_path;
            $deleter($locked->subject_ids, $locked);

            $locked->forceFill(['deleted_records_at' => Carbon::now(), 'package_path' => null])->save();

            return $locked;
        });

        if ($path !== null) {
            $this->disk()->deleteDirectory($path);
        }
        $this->log('archive.'.$decision, $decided, $actorId, ['count' => count($decided->subject_ids)]);
        ArchiveOfferChanged::dispatch($decided, $decision);
        ArchiveOfferChanged::dispatch($decided, 'deleted');

        return $decided;
    }

    /** Offene Angebote ohne Antwort seit `reminder_days` erneut melden. Löscht nie. */
    public function remindDue(?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $limit = $now->copy()->subDays(self::reminderDays());
        $count = 0;
        ArchiveOffer::query()->where('status', 'offered')
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('reminded_at')->where('offered_at', '<=', $limit))
                ->orWhere('reminded_at', '<=', $limit))
            ->orderBy('offered_at')
            ->each(function (ArchiveOffer $offer) use ($now, &$count): void {
                $offer->forceFill(['reminded_at' => $now, 'reminder_count' => $offer->reminder_count + 1])->save();
                ArchiveOfferChanged::dispatch($offer, 'reminded');
                $count++;
            });

        return $count;
    }

    /**
     * IDs einer Unterlagenart, die in offenen Angeboten stehen: Die Löschroutine des Moduls bietet sie nicht erneut an.
     *
     * @return list<string>
     */
    public function pendingIds(string $kind, ?string $organizationId = null): array
    {
        $ids = [];
        ArchiveOffer::query()->where('status', 'offered')->where('kind', $kind)
            ->when($organizationId !== null, fn ($q) => $q->where('organization_id', $organizationId))
            ->each(function (ArchiveOffer $offer) use (&$ids): void {
                array_push($ids, ...$offer->subject_ids);
            });

        return array_values(array_unique($ids));
    }

    /**
     * Pfade der Dateien eines offenen Angebots (für den Download durch das Modul).
     *
     * @return list<string>
     */
    public function files(ArchiveOffer $offer): array
    {
        return $offer->package_path !== null ? $this->disk()->files($offer->package_path) : [];
    }

    /** Prüfsummen des abgelegten Pakets nachrechnen. */
    public function verify(ArchiveOffer $offer): bool
    {
        $disk = $this->disk();
        $path = (string) $offer->package_path;
        $sums = (string) $disk->get($path.'/pruefsummen.sha256');
        if ($sums === '' || hash('sha256', $sums) !== $offer->package_checksum) {
            return false;
        }
        foreach (array_filter(explode("\n", $sums)) as $line) {
            [$hash, $file] = explode('  ', $line, 2);
            if (! $disk->exists($path.'/'.$file) || hash('sha256', (string) $disk->get($path.'/'.$file)) !== $hash) {
                return false;
            }
        }

        return true;
    }

    public function disk(): Filesystem
    {
        return Storage::disk(config('eduksx.archive_offers.disk') ?: null);
    }

    /** @return array{0: string, 1: int} Prüfsumme über pruefsummen.sha256, Anzahl Dateien */
    private function writePackage(string $path, ArchivePackage $package): array
    {
        $disk = $this->disk();
        $sums = [];
        $index = [ArchivePackage::csvLine(['Datei', 'Beschreibung', 'Bytes', 'SHA-256'])];
        foreach ($package->files() as $name => $file) {
            $disk->put($path.'/'.$name, $file['content']);
            $hash = hash('sha256', $file['content']);
            $sums[] = $hash.'  '.$name;
            $index[] = ArchivePackage::csvLine([$name, $file['description'], (string) strlen($file['content']), $hash]);
        }
        $indexContent = "\u{FEFF}".implode("\r\n", $index)."\r\n";
        $disk->put($path.'/verzeichnis.csv', $indexContent);
        $sums[] = hash('sha256', $indexContent).'  verzeichnis.csv';
        $sumsContent = implode("\n", $sums)."\n";
        $disk->put($path.'/pruefsummen.sha256', $sumsContent);

        return [hash('sha256', $sumsContent), count($package->files())];
    }

    /** @param  array<string, mixed>  $details */
    private function log(string $action, ArchiveOffer $offer, ?string $actorId, array $details): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        SecurityLog::record($action, $offer->organization_id, ['offer_id' => $offer->id, 'kind' => $offer->kind] + $details, null,
            $actorId !== null ? new Actor('user', Str::isUuid($actorId) ? $actorId : null) : Actor::system());
    }
}
