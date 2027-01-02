<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Accounts\RequestCheck;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Disclosure\DisclosureRequest;
use EduKSX\Core\Disclosure\DisclosureRequests;
use EduKSX\Core\Disclosure\PersonalData;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Auskunft» (A7, E4-1 bis E4-5; #681) zu {@see DisclosureRequests}: nur die eigene Organisation, nur der Ablauf. Die Angaben selbst
 * stehen allein in der Datei des Schritts `export`, nie auf der Seite und nie auf dem Server. Ohne gültiges Datum der nachgeführten
 * Folgenabschätzung gibt es weder Seite noch Route ({@see PersonalData::assessed()}).
 *
 * @internal
 */
final class DisclosurePage extends PageContent
{
    public static function steps(): array
    {
        return ['find', 'create', 'release', 'reject', 'export', 'decide'];
    }

    public static function problems(string $ability): array
    {
        return DisclosureRequests::contact() === null ? ['Seite «disclosure» meldet jede Auskunft an eduksx.account_management.contact; die Adresse fehlt.'] : [];
    }

    public function data(Request $request): array
    {
        $me = self::account($request);
        $by = $request->user();
        abort_if($by === null, 403);
        $organization = self::organizationId();
        $items = DisclosureRequests::query($organization)->orderByDesc('created_at')->limit(200)->get();
        $names = [];
        $person = function (?string $id) use (&$names, $organization): ?array {
            return $id === null ? null : $names[$id] ??= ['id' => $id, 'name' => self::member($id, $organization)?->name];
        };

        return ['disclosure' => [
            'items' => $items->map(function (DisclosureRequest $item) use ($person, $me, $by, $organization): array {
                $open = $item->isOpen();
                $own = self::same($item->requested_by_id, $me);
                $protected = PersonalData::seesWithheld($organization, $item->account_id, $by);
                $target = self::same($item->account_id, $me);

                return [
                    'id' => $item->id,
                    'person' => $person($item->account_id),
                    'case' => $item->case_reference,
                    'check' => $item->identity_check,
                    'status' => $open || ! in_array($item->status, DisclosureRequest::OPEN, true) ? $item->status : 'expired',
                    'requested_by' => $person($item->requested_by_id),
                    'requested_at' => $item->created_at?->toIso8601ZuluString(),
                    'confirmed_by' => $person($item->confirmed_by_id),
                    'expires_at' => $item->expires_at->toIso8601ZuluString(),
                    'decision' => $protected || $item->decision === 'refused' ? $item->decision : null,   // «auch Zurückgehaltenes» verriete eine Sperre (AS4)
                    'handover' => $item->handover,
                    'can_release' => $open && $item->status === 'pending' && ! $own && ! $target,
                    'can_reject' => $open && $item->status !== 'exported' && ! $target,
                    'can_export' => $open && $item->status !== 'pending' && $own,
                    'can_export_withheld' => $open && $item->status !== 'pending' && $own && $protected,
                    'can_decide' => $open && $item->status === 'exported' && $own,
                ];
            })->reject(fn (array $item): bool => self::same($item['person']['id'] ?? null, $me))->values()->all(),   // ein Gesuch zum eigenen Konto sieht man hier nicht
            'checks' => array_map(fn (RequestCheck $check): array => ['key' => $check->value, 'label' => $check->label()], RequestCheck::cases()),
            'decisions' => self::texts('disclosure_decisions', DisclosureRequests::DECISIONS),
            'handovers' => self::texts('disclosure_handovers', DisclosureRequests::HANDOVERS),
            'hints' => array_values((array) __('eduksx::admin.disclosure_hints')),
        ]];
    }

    public function step(Request $request, string $step): array|Response|null
    {
        $by = $request->user();
        abort_if($by === null, 403);
        $organization = self::organizationId();
        if ($step === 'find') {
            return ['accounts' => $this->find(self::text($request, 'query', 100), $organization, self::account($request))];
        }
        $service = app(DisclosureRequests::class);
        if ($step === 'create') {
            if ($request->boolean('represented')) {
                self::deny('represented', (string) __('eduksx::admin.disclosure_represented'));   // Sperren gegenüber der Vertretung kennt der Core nicht (AS5)
            }
            $service->create($by, $organization, self::text($request, 'account', 64), self::text($request, 'case', 50), RequestCheck::tryFrom((string) $request->string('check')));

            return null;
        }
        $id = self::text($request, 'id', 64);
        if ($step === 'export') {
            return PersonalData::response($service->export($by, $organization, $id, $request->boolean('withheld')));
        }
        match ($step) {
            'release' => $service->release($by, $organization, $id),
            'reject' => $service->reject($by, $organization, $id),
            'decide' => $service->decide($by, $organization, $id, self::text($request, 'decision', 20), (string) $request->string('handover')),
            default => abort(404),
        };

        return null;
    }

    public static function reading(): array
    {
        return ['find'];
    }

    /**
     * Konto suchen statt alle auflisten: ab drei Zeichen, höchstens 20 Treffer, nur die eigene Organisation.
     *
     * @return list<array{id: string, name: string, email: string}>
     */
    private function find(string $query, string $organization, string $me): array
    {
        if (Str::length($query) < 3) {
            self::deny('query', (string) __('eduksx::admin.disclosure_query_short'));
        }
        $out = [];
        foreach (app(ManagedAccounts::class)->accounts($organization) as $account) {
            if (self::same($account->organizationId, $organization) && ! self::same($account->id, $me) && (mb_stripos($account->name, $query) !== false || mb_stripos($account->email, $query) !== false)) {
                $out[] = ['id' => $account->id, 'name' => $account->name, 'email' => $account->email];
                if (count($out) >= 20) {
                    break;
                }
            }
        }

        return $out;
    }

    /** Die Auskunft gilt immer für eine Organisation; ohne sie liesse sich nicht trennen, was dazugehört. */
    private static function organizationId(): string
    {
        $organization = AdminPages::organization();
        abort_if($organization === null, 403);
        abort_unless(app()->bound(ManagedAccounts::class) && DisclosureRequests::installed(), 503);

        return strtolower($organization);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private static function texts(string $group, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = (string) __("eduksx::admin.{$group}.{$key}");
        }

        return $out;
    }
}
