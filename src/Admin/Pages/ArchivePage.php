<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Archive\ArchiveOffer;
use EduKSX\Core\Archive\ArchiveOffers;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Archivangebote» (A8, E4-6, E4-7; #681) zu {@see ArchiveOffers}: Ansehen und Entscheiden verlangen das Recht der Seite **und** das
 * Leserecht am Original (`ArchiveOffers::readUsing()`). Fehlt es, fehlt das Angebot ohne Hinweis. Der Entscheid löscht die Unterlagen in der
 * Anwendung; in Sicherungen bleiben sie, bis diese ablaufen.
 *
 * @internal
 */
final class ArchivePage extends PageContent
{
    public static function steps(): array
    {
        return ['file', 'decide'];
    }

    public function data(Request $request): array
    {
        $by = $request->user();
        abort_if($by === null, 403);
        $organization = AdminPages::organization();
        $items = [];
        $query = $this->query($organization)->orderByRaw("case when status = 'offered' then 0 else 1 end")->orderByDesc('offered_at')->orderBy('id');
        foreach ($query->lazy(100) as $offer) {
            if (! ArchiveOffers::readable($offer, $by)) {
                continue;
            }
            $items[] = [
                'id' => $offer->id,
                'kind' => $offer->kind,
                'status' => $offer->status,
                'records' => count($offer->subject_ids),
                'files' => $offer->isOpen() ? array_map(basename(...), app(ArchiveOffers::class)->files($offer)) : [],
                'offered_at' => $offer->offered_at->toIso8601ZuluString(),
                'reminded_at' => $offer->reminded_at?->toIso8601ZuluString(),
                'reminder_count' => $offer->reminder_count,
                'decided_at' => $offer->decided_at?->toIso8601ZuluString(),
                'decided_by' => $offer->decided_by_id === null ? null : ['id' => $offer->decided_by_id, 'name' => self::member($offer->decided_by_id, $organization)?->name],
            ];
            if (count($items) >= 200) {
                break;
            }
        }

        return ['archive' => [
            'items' => $items,
            'reminder_days' => ArchiveOffers::reminderDays(),
            'decisions' => ['taken_over' => (string) __('eduksx::admin.archive_decisions.taken_over'), 'not_archival' => (string) __('eduksx::admin.archive_decisions.not_archival')],
            'hint' => (string) __('eduksx::admin.archive_hint'),
        ]];
    }

    public function step(Request $request, string $step): ?Response
    {
        $by = $request->user();
        abort_if($by === null, 403);
        $id = self::text($request, 'id', 64);
        $offer = Str::isUuid($id) ? $this->query(AdminPages::organization())->where('status', 'offered')->find($id) : null;
        if (! $offer instanceof ArchiveOffer || ! ArchiveOffers::readable($offer, $by)) {
            self::deny('offer', (string) __('eduksx::admin.not_possible'));
        }
        $actor = self::account($request);
        if ($step === 'decide') {
            $decision = self::text($request, 'decision', 20);
            if (! in_array($decision, ['taken_over', 'not_archival'], true)) {
                self::deny('decision', (string) __('eduksx::admin.not_possible'));
            }
            app(ArchiveOffers::class)->decide($offer, $decision, $actor);   // ohne Notiz: Freitext könnte Personen nennen

            return null;
        }
        $name = self::text($request, 'file', 200);
        foreach (app(ArchiveOffers::class)->files($offer) as $path) {
            if (basename($path) === $name) {
                SecurityLog::step('archive.read', ['type' => 'archive_offer', 'id' => $offer->id], 'ok', $offer->organization_id, ['kind' => $offer->kind, ...(Str::isUuid($actor) ? [] : ['by' => $actor])], null, new Actor('user', Str::isUuid($actor) ? $actor : null));

                return response((string) app(ArchiveOffers::class)->disk()->get($path), 200, [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $name).'"',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }
        self::deny('file', (string) __('eduksx::admin.not_possible'));
    }

    /** @return Builder<ArchiveOffer> */
    private function query(?string $organization): Builder
    {
        return ArchiveOffer::query()->when($organization === null, fn (Builder $q) => $q->whereNull('organization_id'), fn (Builder $q) => $q->where('organization_id', $organization));
    }
}
