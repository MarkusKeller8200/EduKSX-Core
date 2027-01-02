<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use Carbon\CarbonImmutable;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Archive\ArchiveOffer;
use EduKSX\Core\Archive\ArchiveOffers;
use EduKSX\Core\Archive\ArchivePackage;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Disclosure\DisclosureNoticeMail;
use EduKSX\Core\Disclosure\DisclosureRequest;
use EduKSX\Core\Disclosure\DisclosureRequests;
use EduKSX\Core\Disclosure\DisclosureSection;
use EduKSX\Core\Disclosure\PersonalData;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Retention\RetentionRun;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\Fixtures\Admin\OldNotes;
use EduKSX\Core\Tests\Fixtures\Admin\PageNote;
use EduKSX\Core\Tests\Fixtures\Admin\PageNotes;
use EduKSX\Core\Tests\Fixtures\Admin\PageUser;
use EduKSX\Core\Trash\Trash;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Seiten «Auskunft», «Archivangebote», «Papierkorb» und «Löschfristen» (#681, E4-1 bis E4-10). Alle Daten erfunden. */
final class RecordsContentPagesTest extends ContentPagesTestCase
{
    private const INPUT = ['case' => 'AUS-2027-0007', 'check' => 'in_person'];

    /** @var list<string> */
    private array $deleted = [];

    protected function areas(): array
    {
        return ['history', 'security', 'account-management', 'passkeys', 'archive', 'disclosure'];
    }

    protected function pages(): array
    {
        return ['disclosure' => 'disclosure.manage', 'archive' => 'archive.decide', 'trash' => 'trash.view', 'retention' => 'retention.view'];
    }

    protected function roles(): array
    {
        return [
            'reader' => ['terms.read'],
            'viewer' => ['trash.view', 'notes.trash', 'archive.decide'],
            'admin' => ['disclosure.manage', 'archive.decide', 'trash.view', 'notes.trash', 'retention.view'],
            'restorer' => ['trash.restore'],
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set(['eduksx.trash.restore_ability' => 'trash.restore', 'eduksx.disclosure.assessed_on' => '2026-12-31', 'eduksx.retention.enabled' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Schema::create('page_notes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('account_id', 64)->nullable();
            $t->string('text');
            $t->string('health')->nullable();
            $t->boolean('guarded')->default(false);
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            $t->uuid('deleted_by_id')->nullable();
        });
        DataClasses::define(['page_notes' => ['id' => 'internal', 'organization_id' => 'internal', 'account_id' => 'internal', 'text' => 'personal', 'health' => 'sensitive', 'guarded' => 'internal']]);
        PersonalData::register(new DisclosureSection('notes', 'Notizen', 'page_notes', ['account_id'], fields: ['text', 'health'], withheld: fn ($row): bool => (bool) $row->guarded));
        PersonalData::authorizeUsing(fn (PageUser $by, string $organization, string $account): bool => $by->organization_id === $organization && PageUser::query()->find($account)?->organization_id === $organization);
        Trash::register(new PageNotes);
        RetentionRun::register(new OldNotes);
        RetentionRun::organizationsUsing(fn (): array => [self::A, self::B]);
        ArchiveOffers::deleteUsing('protocols', function (array $ids): void {
            array_push($this->deleted, ...$ids);
        });
    }

    protected function tearDown(): void
    {
        ArchiveOffers::deleteUsing('protocols', null);
        ArchiveOffers::readUsing('protocols', null);
        PersonalData::reset();
        DataClasses::reset();
        Trash::reset();
        RetentionRun::reset();
        OldNotes::$due = [];
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $values */
    private function note(PageUser $account, array $values = []): PageNote
    {
        return OrganizationContext::run((string) $account->organization_id, fn (): PageNote => PageNote::query()->create(['account_id' => $account->id, 'text' => 'Notiz', ...$values]));
    }

    private function warnings(): string
    {
        config(['eduksx.system.checks' => ['admin_pages']]);   // andere Prüfungen brauchen Tabellen, die hier fehlen

        return implode(' ', array_map(fn (SystemCheck $c): string => $c->hint, SystemChecks::run()));
    }

    public function test_pages_need_their_right_and_the_restore_right_stands_alone(): void
    {
        $this->assertSame([], AdminPages::problems());
        $this->as($this->person(1, 'reader'));
        foreach (array_keys($this->pages()) as $page) {
            $this->page($page)->assertForbidden();
        }
        $this->as($this->person(2, 'admin'), fresh: false);
        foreach (['disclosure' => 'create', 'archive' => 'decide', 'trash' => 'restore'] as $page => $step) {
            $this->step($page, $step)->assertStatus(423);
        }

        config(['eduksx.access.roles.admin' => ['trash.view', 'trash.restore'], 'eduksx.account_management.contact' => null]);
        $problems = implode(' ', AdminPages::problems());
        $this->assertStringContainsString('«trash.restore» steht allein in einer eigenen Rolle, nicht zusammen mit anderen in «admin» (E4-8)', $problems);
        $this->assertStringContainsString('account_management.contact', $problems);
        config(['eduksx.admin_pages.pages' => []]);   // ohne Seite gilt es auch: Die API prüft dasselbe Recht
        $this->assertStringContainsString('(E4-8)', implode(' ', AdminPages::problems()));
    }

    public function test_disclosure_is_locked_without_a_valid_assessment_date(): void
    {
        $this->as($this->person(1, 'admin'));
        $this->page('disclosure')->assertOk();
        foreach ([null, now()->addDays(2)->toDateString()] as $date) {
            config(['eduksx.disclosure.assessed_on' => $date]);
            $this->assertNotContains('disclosure', AdminPages::enabled());
            $this->page('disclosure')->assertNotFound();
            $this->step('disclosure', 'create')->assertNotFound();
            $this->assertStringContainsString('assessed_on', $this->warnings());
        }
    }

    public function test_plain_disclosure_goes_straight_into_the_answer(): void
    {
        $admin = $this->person(1, 'admin');
        $target = $this->person(2, 'reader');
        $foreign = $this->person(3, 'reader', self::B);
        $this->note($target);
        $this->as($admin);
        $this->step('disclosure', 'find', ['query' => 'Pe'])->assertJsonValidationErrors('query');
        $this->assertSame([$target->id], array_column($this->step('disclosure', 'find', ['query' => 'person'])->assertOk()->json('result.accounts'), 'id'));

        $input = ['account' => $target->id] + self::INPUT;
        $this->step('disclosure', 'create', ['check' => 'phone'] + $input)->assertJsonValidationErrors('check');
        $this->step('disclosure', 'create', ['represented' => true] + $input)->assertJsonValidationErrors('represented');   // B2b AS5
        $this->step('disclosure', 'create', ['case' => 'Petra Muster'] + $input)->assertJsonValidationErrors('case');
        foreach ([$foreign->id, $admin->id] as $wrong) {
            $this->step('disclosure', 'create', ['account' => $wrong] + $input)->assertJsonValidationErrors('account');
        }
        $this->step('disclosure', 'create', $input)->assertOk();
        $item = $this->page('disclosure')->json('disclosure.items.0');
        $this->assertSame(['ready', 'Person 2', true, false, false], [$item['status'], $item['person']['name'], $item['can_export'], $item['can_release'], $item['can_decide']]);

        $file = $this->step('disclosure', 'export', ['id' => $item['id']])->assertOk();
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $file->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Notiz', (string) $file->getContent());
        $this->assertSame([], Storage::disk('local')->allFiles());
        Mail::assertQueued(DisclosureNoticeMail::class, function (DisclosureNoticeMail $mail) use ($target): bool {
            $text = $mail->render();

            return $mail->hasTo('kontrolle@schule.example') && ! str_contains($text, $target->id) && ! str_contains($text, 'Person 2') && ! str_contains($text, 'AUS-2027');
        });

        $this->step('disclosure', 'decide', ['id' => $item['id'], 'decision' => 'open'])->assertJsonValidationErrors('handover');
        $this->step('disclosure', 'decide', ['id' => $item['id'], 'decision' => 'complete', 'handover' => 'in_person'])->assertJsonValidationErrors('decision');
        $this->step('disclosure', 'decide', ['id' => $item['id'], 'decision' => 'open', 'handover' => 'registered'])->assertOk();
        $this->step('disclosure', 'export', ['id' => $item['id']])->assertJsonValidationErrors('request');
        $this->assertSame(['personal_data.requested', 'personal_data.disclosed', 'personal_data.release_decided'], DB::table('security_events')->where('action', 'like', 'personal_data.%')->orderBy('id')->pluck('action')->all());
        $this->assertStringNotContainsString('Notiz', (string) DB::table('security_events')->pluck('details')->implode(' '));
    }

    public function test_sensitive_data_and_protected_accounts_need_a_second_person(): void
    {
        $first = $this->person(1, 'admin');
        $second = $this->person(2, 'admin');
        $target = $this->person(3, 'reader');
        $this->as($first)->step('disclosure', 'create', ['account' => $target->id] + self::INPUT)->assertOk();
        $id = (string) DisclosureRequest::query()->value('id');
        $this->assertSame('ready', DisclosureRequest::query()->value('status'));

        // inzwischen kommt eine besonders schützenswerte Angabe dazu: Der Abruf wartet wieder
        $this->note($target, ['health' => 'Allergie']);
        $this->step('disclosure', 'export', ['id' => $id])->assertJsonValidationErrors('request');
        $this->assertSame('pending', DisclosureRequest::query()->value('status'));
        Mail::assertNothingQueued();
        $this->step('disclosure', 'release', ['id' => $id])->assertJsonValidationErrors('request');
        $this->as($this->person(4, 'admin', self::B))->step('disclosure', 'release', ['id' => $id])->assertJsonValidationErrors('request');
        $this->as($second);
        $this->step('disclosure', 'release', ['id' => $id])->assertOk();
        $this->step('disclosure', 'export', ['id' => $id])->assertJsonValidationErrors('request');   // nur wer die Identität geprüft hat
        $this->as($first)->step('disclosure', 'export', ['id' => $id])->assertOk();
        $this->assertSame([$second->id], DB::table('security_events')->where('action', 'personal_data.released')->pluck('actor_id')->all());

        // geschütztes Konto: auch ohne schützenswerte Angaben; das betroffene Konto sieht und entscheidet nichts
        $this->step('disclosure', 'create', ['account' => $second->id, 'case' => 'AUS-2027-0008', 'check' => 'call_back'])->assertOk();
        $own = DisclosureRequest::query()->where('account_id', $second->id)->firstOrFail();
        $this->assertSame('pending', $own->status);
        $this->as($second);
        $this->assertNotContains($own->id, array_column($this->page('disclosure')->json('disclosure.items'), 'id'));
        $this->step('disclosure', 'release', ['id' => $own->id])->assertUnprocessable();
        $this->step('disclosure', 'reject', ['id' => $own->id])->assertUnprocessable();
    }

    /** B2b AS2: Weder die Seite noch die Auskunft der Person verraten, dass etwas zurückgehalten ist. */
    public function test_withheld_data_shows_only_with_the_right_and_leaves_no_trace(): void
    {
        $first = $this->person(1, 'admin');
        $target = $this->person(3, 'reader');
        $this->note($target, ['guarded' => true]);
        $this->as($first)->step('disclosure', 'create', ['account' => $target->id] + self::INPUT)->assertOk();
        $this->assertSame('ready', DisclosureRequest::query()->value('status'));

        PersonalData::withheldUsing(fn (PageUser $by): bool => $by->is($first));
        $id = DisclosureRequest::query()->value('id');
        $this->step('disclosure', 'export', ['id' => $id])->assertJsonValidationErrors('request');
        $this->as($this->person(2, 'admin'))->step('disclosure', 'release', ['id' => $id])->assertOk();
        $this->as($first);
        $this->assertArrayNotHasKey('withheld', $this->step('disclosure', 'export', ['id' => $id])->assertOk()->json());
        $held = $this->step('disclosure', 'export', ['id' => $id, 'withheld' => true])->assertOk()->json();
        $this->assertSame([[], 1], [$held['sections'], count($held['withheld'])]);
        $this->step('disclosure', 'decide', ['id' => $id, 'decision' => 'complete', 'handover' => 'in_person'])->assertOk();

        $this->assertSame('complete', $this->page('disclosure')->json('disclosure.items.0.decision'));
        $this->as($this->person(5, 'admin'));
        $this->assertNull($this->page('disclosure')->json('disclosure.items.0.decision'));   // ohne das Recht kein Hinweis auf eine Sperre

        $own = (string) json_encode(array_filter(PersonalData::forPerson($target)['sections'], fn (array $s): bool => in_array($s['key'], ['notes', 'disclosure_requests', 'security_events'], true)));
        foreach (['personal_data.released', 'decision"', 'confirmed_by', 'zurückgehalten'] as $trace) {
            $this->assertStringNotContainsString($trace, $own);
        }
        $this->assertStringContainsString('personal_data.release_decided', $own);
    }

    /** B2b AS6: Dasselbe Gesuch mit und ohne Sperre sieht für die Person gleich aus, auch nach einer späteren Freigabe. */
    public function test_own_disclosure_is_the_same_with_and_without_protection(): void
    {
        $first = $this->person(1, 'admin');
        $second = $this->person(2, 'admin');
        PersonalData::withheldUsing(fn (): bool => true);
        $seen = [];
        foreach ([3 => false, 4 => true] as $n => $guarded) {
            $this->travelTo('2027-01-04 08:00:00');
            $target = $this->person($n, 'reader');
            $this->note($target, ['guarded' => $guarded]);
            $this->as($first)->step('disclosure', 'create', ['account' => $target->id] + self::INPUT)->assertOk();
            $id = DisclosureRequest::query()->where('account_id', $target->id)->value('id');
            $this->travel(1)->days();
            if ($guarded) {
                $seen['pending'] = $this->ownRequests($target);
                $this->as($second)->step('disclosure', 'release', ['id' => $id])->assertOk();
            }
            $seen[$n] = $this->ownRequests($target);
        }
        $this->assertSame($seen[3], $seen['pending']);
        $this->assertSame($seen[3], $seen[4]);
    }

    private function ownRequests(PageUser $target): string
    {
        $sections = array_column(PersonalData::forPerson($target)['sections'], null, 'key');
        $events = array_values(array_filter($sections['security_events']['rows'], fn (array $row): bool => $row['action'] !== PersonalData::ACTION));

        return (string) json_encode([$sections['disclosure_requests'], $events, $sections['security_events']['omitted']]);
    }

    public function test_requests_expire_and_vanish_with_the_account(): void
    {
        $admin = $this->person(1, 'admin');
        $target = $this->person(2, 'reader');
        $this->as($admin)->step('disclosure', 'create', ['account' => $target->id] + self::INPUT)->assertOk();
        $this->travel(8)->days();
        $this->as($admin)->step('disclosure', 'export', ['id' => DisclosureRequest::query()->value('id')])->assertJsonValidationErrors('request');
        $this->assertSame(0, DisclosureRequests::prune());
        $this->assertSame('expired', DisclosureRequest::query()->value('status'));
        $this->travel(31)->days();
        $this->assertSame(1, DisclosureRequests::prune());

        $this->as($admin)->step('disclosure', 'create', ['account' => $target->id] + self::INPUT)->assertOk();
        $this->assertSame(1, DisclosureRequests::forgetAccount(strtoupper($admin->id)));   // niemand könnte es noch abrufen
        $this->step('disclosure', 'create', ['account' => $target->id] + self::INPUT)->assertOk();
        $this->assertSame(1, DisclosureRequests::forgetAccount($target->id));
    }

    public function test_archive_offers_need_the_right_on_the_original(): void
    {
        $admin = $this->person(1, 'admin');
        $package = (new ArchivePackage)->addPdf('protokoll.pdf', "%PDF-1.7\nErfunden", 'Protokoll');
        $offers = app(ArchiveOffers::class);
        $offer = $offers->offer('protocols', 'protocol', ['p1', 'p2'], $package, self::A);
        $foreign = $offers->offer('protocols', 'protocol', ['p3'], $package, self::B);

        $this->as($admin);
        $this->assertSame([], $this->page('archive')->assertOk()->json('archive.items'));
        $this->assertStringContainsString('readUsing() fehlt für: protocols', $this->warnings());
        ArchiveOffers::readUsing('protocols', fn (PageUser $by, array $ids): bool => $by->role === 'admin' && $ids !== []);
        $this->assertStringNotContainsString('readUsing()', $this->warnings());
        $item = $this->page('archive')->json('archive.items');
        $this->assertSame([[$offer->id, 2]], array_map(fn (array $i): array => [$i['id'], $i['records']], $item));
        $this->assertContains('protokoll.pdf', $item[0]['files']);

        $file = $this->step('archive', 'file', ['id' => $offer->id, 'file' => 'protokoll.pdf'])->assertOk();
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $this->step('archive', 'file', ['id' => $offer->id, 'file' => '../'.$foreign->id.'/protokoll.pdf'])->assertJsonValidationErrors('file');
        $this->step('archive', 'decide', ['id' => $foreign->id, 'decision' => 'taken_over'])->assertJsonValidationErrors('offer');
        $this->as($this->person(2, 'viewer'))->step('archive', 'decide', ['id' => $offer->id, 'decision' => 'taken_over'])->assertJsonValidationErrors('offer');
        $this->assertSame([], $this->deleted);
        $this->as($admin)->step('archive', 'decide', ['id' => $offer->id, 'decision' => 'taken_over'])->assertOk();
        $this->assertSame(['p1', 'p2'], $this->deleted);
        $this->assertSame('offered', ArchiveOffer::query()->find($foreign->id)?->status);
        $this->assertSame(1, DB::table('security_events')->where('action', 'archive.read')->count());
    }

    public function test_trash_shows_by_kind_and_restores_only_with_the_own_right(): void
    {
        $admin = $this->person(1, 'admin');
        $restorer = $this->person(2, 'admin,restorer');
        $blind = $this->person(3, 'restorer');
        $this->as($admin);
        $note = $this->note($admin, ['text' => 'Gelöschtes']);
        $note->delete();
        $foreign = $this->note($this->person(4, 'admin', self::B));
        OrganizationContext::run(self::B, fn () => $foreign->delete());

        $data = $this->page('trash')->assertOk()->json('trash');
        $this->assertSame(['Gelöschtes'], array_column($data['items'], 'title'));
        $this->assertFalse($data['can']['restore']);
        $this->step('trash', 'restore', ['kind' => 'notes', 'id' => $note->id])->assertForbidden();
        $this->as($blind)->step('trash', 'restore', ['kind' => 'notes', 'id' => $note->id])->assertForbidden();   // nur, was sie auch ansehen darf

        $this->as($restorer);
        $this->assertTrue($this->page('trash')->json('trash.can.restore'));
        $this->step('trash', 'restore', ['kind' => 'notes', 'id' => $foreign->id])->assertJsonValidationErrors('id');
        $this->step('trash', 'restore', ['kind' => 'notes', 'id' => $note->id])->assertOk();
        $this->assertNull(DB::table('page_notes')->where('id', $note->id)->value('deleted_at'));
    }

    public function test_retention_shows_small_numbers_and_dates_coarsely(): void
    {
        CarbonImmutable::setTestNow('2027-03-10 08:00:00');
        $this->travelTo('2027-03-10 08:00:00');
        $this->as($this->person(1, 'admin'));
        $show = function (array $due): array {
            OldNotes::$due = [self::A => $due, self::B => array_fill(0, 9, ['2020-01-01', 'x'])];
            $response = $this->page('retention')->assertOk();
            $this->assertStringNotContainsString('2027-01-17', (string) $response->getContent());
            $row = collect($response->json('retention.items'))->firstWhere('category', 'old_notes');

            return [$row['count'], $row['soon'], $row['oldest_month']];
        };
        $persons = fn (int $n, int $of): array => array_map(fn (int $i): array => ['2027-01-17', 'p'.($i % $of)], range(1, $n));

        $this->assertSame([0, 0, null], $show([]));
        $this->assertSame(['< 5', '< 5', null], $show([...$persons(4, 4), ['2027-03-20', 'p9']]));
        $this->assertSame([6, 0, null], $show($persons(6, 4)));             // sechs Einträge, vier Personen
        $this->assertSame([6, 0, '2027-01'], $show($persons(6, 5)));
        $this->assertSame([6, 0, null], $show([...$persons(5, 5), ['2027-01-17', null]]));   // Zahl der Personen unbekannt
        $data = $this->page('retention')->json('retention');
        $this->assertSame(['< 5', true], [$data['waiting'], $data['complete']]);
        $this->assertArrayNotHasKey('total', $data);
    }
}
