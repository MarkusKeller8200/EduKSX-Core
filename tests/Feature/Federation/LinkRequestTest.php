<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\LinkRequests;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Federation\RedirectsLinks;
use EduKSX\Core\Federation\RetiresAccounts;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Nach dem Lösen: Die Kontoverwaltung bestätigt, gibt ein neues Konto frei oder nennt das richtige (KONZEPT-ANMELDUNG §4a, VK4 b und d; #500). Alle Werte erfunden. */
final class LinkRequestTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example.test';

    private const PERSON = '0f1e2d3c-0000-4000-8000-000000000017';

    private const RIGHT = '0f1e2d3c-0000-4000-8000-000000000016';

    private const NEW = '0f1e2d3c-0000-4000-8000-000000000020';

    /** löst */
    private const FIRST = '0f1e2d3c-0000-4000-8000-000000000018';

    /** gibt frei */
    private const SECOND = '0f1e2d3c-0000-4000-8000-000000000019';

    /** bestätigt oder stimmt zu */
    private const THIRD = '0f1e2d3c-0000-4000-8000-000000000021';

    private RequestAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['federation', 'security'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.providers', ['ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.federation.link_requests', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23T08:00:00Z'));
        $this->accounts = new RequestAccounts([
            ['id' => self::PERSON, 'login' => 'lehrperson@example.test'],
            ['id' => self::RIGHT, 'login' => 'richtig@example.test', 'password' => 'Passwort-0016'],
            ['id' => self::FIRST, 'login' => 'eins@example.test', 'password' => 'Passwort-0018', 'privileged' => true],
            ['id' => self::SECOND, 'login' => 'zwei@example.test', 'password' => 'Passwort-0019', 'privileged' => true],
            ['id' => self::THIRD, 'login' => 'drei@example.test', 'password' => 'Passwort-0021', 'privileged' => true],
        ]);
        Federation::accountsUsing($this->accounts);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function identity(string $subject = 'sub-0001'): Identity
    {
        return new Identity('ident', self::ISSUER, $subject, freshFactor: true);
    }

    private function request(?string $as = null, bool $fresh = true): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));
        StepUp::forget($request);
        if ($as !== null) {
            Auth::setUser($this->accounts->find($as) ?? $this->fail('Konto fehlt'));
        } else {
            Auth::forgetUser();
        }
        if ($fresh) {
            StepUp::confirmed($request);
        }

        return $request;
    }

    /** Verknüpft und durch die erste Person gelöst. */
    private function unlinked(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        LinkManagement::unlinkFor($this->request(self::FIRST), (string) DB::table(Federation::TABLE)->value('id'));
    }

    /** Anmeldung über den Anbieter; gibt das Ziel der Weiterleitung zurück. */
    private function login(string $subject = 'sub-0001'): string
    {
        return (string) FederatedLogin::complete($this->request(), self::identity($subject), $this->accounts)->headers->get('Location');
    }

    private function code(string $subject = 'sub-0001'): string
    {
        $this->assertStringEndsWith('/anmelden/extern/verknuepfen', $this->login($subject));

        $this->accounts->personLogin = false;   // seither ohne eigenes Anmeldemittel, sonst bestätigt die Person selbst

        return FederatedLogin::requestConfirmation($this->request());
    }

    private function released(): string
    {
        $this->unlinked();
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');

        return $this->code();
    }

    private function assertFails(string $reason, callable $step): void
    {
        try {
            $step();
        } catch (FederationFailed $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail('Nicht abgewiesen: '.$reason);
    }

    /** @return list<array{string, ?string, ?string}> */
    private function events(string $like): array
    {
        return DB::table('security_events')->where('action', 'like', $like)->orderBy('id')->get()->map(fn ($e): array => [$e->action, $e->actor_id, $e->target_id])->all();
    }

    public function test_zweite_person_bestaetigt_das_bisherige_konto(): void
    {
        $code = $this->released();
        $this->assertMatchesRegularExpression('/^[2-9A-Z]{5}-[2-9A-Z]{5}$/', $code);
        $row = (string) json_encode(DB::table(LinkRequests::TABLE)->sole());
        $this->assertStringNotContainsString('sub-0001', $row);
        $this->assertStringNotContainsString(str_replace('-', '', $code), $row);

        $this->assertSame(['previous' => true, 'own_login' => false, 'target' => null, 'requested_at' => '2026-12-23 08:00:00', 'expires_at' => '2026-12-30 08:00:00'],
            LinkManagement::linkRequest($this->request(self::THIRD), self::PERSON, 'ident', strtolower($code)));
        LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code);
        $this->assertSame(0, DB::table(Federation::TABLE)->count(), 'wirksam erst mit der Anmeldung');
        $this->assertSame('account', IdentityLinks::blocksOf(self::PERSON)[0]['decision']);
        $this->assertSame([['identity.link_confirmed', self::THIRD, self::PERSON]], $this->events('identity.link_confirmed'));
        $this->assertSame('confirmed', end($this->accounts->changes)[1]);

        $this->assertStringEndsWith('/start/'.self::PERSON, $this->login());
        $this->assertSame(self::PERSON, IdentityLinks::accountFor(self::identity()));
        $this->assertSame(0, DB::table(LinkRequests::TABLE)->count() + DB::table(IdentityLinks::BLOCKS)->count() + DB::table(IdentityLinks::BLOCKED_IDENTITIES)->count());
        $this->assertStringNotContainsString('sub-0001', (string) json_encode(DB::table('security_events')->get()));
    }

    #[DataProvider('involved')]
    public function test_wer_geloest_oder_freigegeben_hat_bestaetigt_nicht(string $as): void
    {
        $code = $this->released();
        $this->assertFalse(LinkManagement::mayDecide($this->request($as), self::PERSON, 'ident'));
        $this->assertFails('confirm_by_other', fn () => LinkManagement::linkRequest($this->request($as), self::PERSON, 'ident', $code));
        $this->assertFails('confirm_by_other', fn () => LinkManagement::confirmLink($this->request($as), self::PERSON, 'ident', $code));
        $this->assertFails('confirm_by_other', fn () => LinkManagement::allowNewAccount($this->request($as), self::PERSON, 'ident', $code));
        $this->assertNull(DB::table(LinkRequests::TABLE)->value('decision'));
        $this->assertContains(['identity.unlink_refused', $as, self::PERSON], $this->events('identity.unlink_refused'), 'auch die Abweisung steht im Protokoll');
    }

    /** @return array<string, array{string}> */
    public static function involved(): array
    {
        return ['gelöst' => [self::FIRST], 'freigegeben' => [self::SECOND]];
    }

    public function test_anlass_und_unbekanntes_loesen(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::FIRST);
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');
        $code = $this->code();
        $this->assertFails('confirm_by_other', fn () => LinkManagement::confirmLink($this->request(self::FIRST), self::PERSON, 'ident', $code));

        $this->assertTrue(LinkManagement::mayDecide($this->request(self::THIRD), self::PERSON, 'ident'));

        DB::table(IdentityLinks::BLOCKS)->update(['involved_ids' => null]);   // Bestand von vor #500
        $this->assertFalse(LinkManagement::mayDecide($this->request(self::THIRD), self::PERSON, 'ident'), 'für alle (VK4 h)');
        $this->assertFails('confirm_by_other', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
    }

    public function test_nur_mit_frischem_faktor_recht_und_nie_am_eigenen_konto(): void
    {
        $code = $this->released();
        $this->assertFails('step_up_failed', fn () => LinkManagement::confirmLink($this->request(self::THIRD, fresh: false), self::PERSON, 'ident', $code));
        $this->assertFails('unlink_refused', fn () => LinkManagement::confirmLink($this->request(self::RIGHT), self::PERSON, 'ident', $code));
        $this->assertFails('unlink_refused', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::THIRD, 'ident', $code));
    }

    public function test_code_falsch_abgelaufen_und_gedrosselt(): void
    {
        $code = $this->released();
        $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', 'AAAAA-AAAAA'));
        CarbonImmutable::setTestNow('2026-12-30T08:00:01Z');
        $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
        $this->assertSame(1, LinkRequests::prune());

        CarbonImmutable::setTestNow('2026-12-31T08:00:00Z');
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');
        $code = $this->code();
        for ($i = 0; $i < 5; $i++) {
            $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', 'AAAAA-AAAAA'));
        }
        $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
    }

    /** Ein Entscheid gilt nur, solange die Freigabe gilt, und nur für den Stand, für den er getroffen wurde. */
    public function test_entscheid_endet_mit_der_freigabe(): void
    {
        $code = $this->released();
        CarbonImmutable::setTestNow('2026-12-26T08:00:00Z');
        LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code);
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');
        $this->assertStringEndsWith('/verknuepfen', $this->login(), 'neue Freigabe, neuer Entscheid');
        $code = FederatedLogin::requestConfirmation($this->request());
        LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code);
        CarbonImmutable::setTestNow('2027-01-02T08:00:01Z');
        $this->assertStringEndsWith('/verknuepfen', $this->login());
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
    }

    public function test_ohne_freigabe_kein_entscheid_und_gesperrtes_konto_bleibt_draussen(): void
    {
        $this->unlinked();
        $code = $this->code();
        $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');
        LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code);
        $this->accounts->locked[] = self::PERSON;
        $this->assertFails('account_locked', fn () => $this->login());
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
    }

    /** Neues Konto in Ident: andere Identität, darum nur ausdrücklich. */
    public function test_andere_identitaet_nur_ausdruecklich(): void
    {
        $this->unlinked();
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');
        $code = $this->code('sub-0002');
        $this->assertFalse(LinkManagement::linkRequest($this->request(self::THIRD), self::PERSON, 'ident', $code)['previous']);
        $this->assertFails('link_request_other_identity', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
        $this->assertFails('link_request_other_identity', fn () => LinkManagement::allowNewAccount($this->request(self::THIRD), self::PERSON, 'ident', $code));
        LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code, otherIdentity: true);
        $this->assertStringEndsWith('/verknuepfen', $this->login('sub-0001'), 'gilt nur für die Identität der Anfrage');
        $this->assertStringEndsWith('/start/'.self::PERSON, $this->login('sub-0002'));
    }

    /** VK4 b gilt nur ohne eigenes Anmeldemittel; ein neues Konto lässt sich auch sonst freigeben. */
    public function test_mit_eigenem_anmeldemittel_bestaetigt_die_person(): void
    {
        $code = $this->released();
        $this->accounts->personLogin = true;
        $this->assertTrue(LinkManagement::linkRequest($this->request(self::THIRD), self::PERSON, 'ident', $code)['own_login']);
        $this->assertFails('confirm_by_person', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
        LinkManagement::allowNewAccount($this->request(self::THIRD), self::PERSON, 'ident', $code);
        $this->assertSame('new_account', DB::table(LinkRequests::TABLE)->value('decision'));
    }

    /** Mit dem Verknüpfen ist jeder frühere Entscheid erledigt, auch für eine andere Identität. */
    public function test_entscheid_gilt_nach_eigener_verknuepfung_nicht_weiter(): void
    {
        $this->unlinked();
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');
        $code = $this->code('sub-0002');
        LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code, otherIdentity: true);
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertSame(0, DB::table(LinkRequests::TABLE)->count());
        IdentityLinks::unlink(self::identity());
        $this->assertStringEndsWith('/verknuepfen', $this->login('sub-0002'));
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
    }

    public function test_bestaetigung_nur_mit_geltendem_entscheid(): void
    {
        $this->released();
        $this->assertFails('relink_not_released', fn () => IdentityLinks::linkConfirmed(self::identity(), self::PERSON));
        $this->assertSame([0, 1], [DB::table(Federation::TABLE)->count(), DB::table(IdentityLinks::BLOCKS)->count()]);
    }

    public function test_neue_anfrage_nur_ohne_entscheid_und_neuer_anlass_hebt_ihn_auf(): void
    {
        $code = $this->released();
        $second = FederatedLogin::requestConfirmation($this->request());
        $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
        LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $second);
        $this->assertNull(LinkRequests::open(self::identity()));
        IdentityLinks::block(self::ISSUER, self::PERSON, involved: [self::FIRST]);
        $this->assertSame(0, DB::table(LinkRequests::TABLE)->count());
    }

    /** Der Zähler liegt je nach Modul in derselben Datenbank und darf nicht mit der Abweisung verschwinden. */
    public function test_drosselung_mit_zaehler_in_der_datenbank(): void
    {
        Schema::create('cache', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->text('value');
            $t->integer('expiration');
        });
        config(['cache.default' => 'database', 'cache.stores.database' => ['driver' => 'database', 'table' => 'cache', 'connection' => null]]);
        app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstances();
        $code = $this->released();
        for ($i = 0; $i < 5; $i++) {
            $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', 'AAAAA-AAAAA'));
        }
        $this->assertGreaterThan(0, DB::table('cache')->count());
        $this->assertFails('link_request_unknown', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
    }

    /** Vor der Migration zu #500 geht alles Bisherige weiter; das Neue weist klar ab. */
    public function test_ohne_neue_migration(): void
    {
        Schema::drop(LinkRequests::TABLE);
        Schema::table(IdentityLinks::BLOCKS, fn (Blueprint $t) => $t->dropColumn('involved_ids'));
        Schema::table(IdentityLinks::BLOCKS, fn (Blueprint $t) => $t->dropColumn('released_to_id'));
        $this->unlinked();
        $this->assertFails('not_configured', fn () => LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', self::RIGHT));
        LinkManagement::release($this->request(self::SECOND), self::PERSON, 'ident');
        $this->assertStringEndsWith('/verknuepfen', $this->login());
        $this->assertFalse(FederatedLogin::mayRequestConfirmation($this->request()));
        $this->assertFails('confirm_by_other', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', 'AAAAA-AAAAA'));
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertSame(self::PERSON, IdentityLinks::accountFor(self::identity()));
    }

    public function test_neues_konto_ausdruecklich_freigegeben(): void
    {
        $code = $this->released();
        $this->accounts->provisionAs = self::NEW;
        LinkManagement::allowNewAccount($this->request(self::THIRD), self::PERSON, 'ident', $code);
        $this->assertNull(IdentityLinks::blocksOf(self::PERSON)[0]['released_until']);
        $this->assertNull(IdentityLinks::identityBlock(self::identity()));
        $this->assertFails('identity_blocked', fn () => IdentityLinks::link(self::identity(), self::RIGHT));   // neu heisst neu
        $this->assertSame([], $this->accounts->retired);
        $this->assertSame(self::PERSON, IdentityLinks::replacedAccount(self::identity()));

        $this->assertStringEndsWith('/start/'.self::NEW, $this->login());
        $this->assertSame([self::PERSON], $this->accounts->retired);
        $this->assertSame(self::NEW, IdentityLinks::accountFor(self::identity()));
        $this->assertSame([1, 0, 0], [DB::table(IdentityLinks::BLOCKS)->count(), DB::table(IdentityLinks::BLOCKED_IDENTITIES)->count(), DB::table(LinkRequests::TABLE)->count()]);
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity('sub-0002'), self::PERSON));
        $this->assertSame([['identity.account_replaced', null, self::PERSON]], $this->events('identity.account_replaced'));
    }

    public function test_ohne_pruefung_des_bisherigen_entsteht_kein_neues_konto(): void
    {
        $code = $this->released();
        $this->accounts->provisionAs = self::NEW;
        LinkManagement::allowNewAccount($this->request(self::THIRD), self::PERSON, 'ident', $code);
        $this->accounts->failRetiring = true;
        try {
            $this->login();
            $this->fail('Modul nicht bereit');
        } catch (RuntimeException) {
        }
        $this->assertSame([0, 1, 1], [DB::table(Federation::TABLE)->count(), DB::table(IdentityLinks::BLOCKED_IDENTITIES)->count(), DB::table(LinkRequests::TABLE)->count()]);
    }

    /** VK4 d: zwei Personen, danach bestätigt die Person das richtige Konto selbst. */
    public function test_irrtuemlich_verknuepftes_konto_korrigieren(): void
    {
        $this->unlinked();
        LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', self::RIGHT);
        $code = $this->code();
        $this->assertFails('identity_blocked', fn () => IdentityLinks::link(self::identity(), self::RIGHT));   // erst nach der Zustimmung
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity(), self::PERSON));
        $this->assertSame(self::RIGHT, LinkManagement::linkRequest($this->request(self::THIRD), self::PERSON, 'ident', $code)['target']);
        $this->assertFails('confirm_by_other', fn () => LinkManagement::agreeToTarget($this->request(self::SECOND), self::PERSON, 'ident', $code, self::RIGHT));
        $this->assertFails('link_target_refused', fn () => LinkManagement::agreeToTarget($this->request(self::THIRD), self::PERSON, 'ident', $code, self::FIRST));
        $this->assertFails('link_target_refused', fn () => LinkManagement::confirmLink($this->request(self::THIRD), self::PERSON, 'ident', $code));
        LinkManagement::agreeToTarget($this->request(self::THIRD), self::PERSON, 'ident', $code, self::RIGHT);
        $this->assertSame([[self::PERSON, 'corrected'], [self::RIGHT, 'target']], array_slice($this->accounts->changes, -2));

        $this->assertStringEndsWith('/verknuepfen', $this->login(), 'die Person bestätigt selbst');
        $this->assertStringEndsWith('/start/'.self::RIGHT, (string) FederatedLogin::confirm($this->request(), $this->accounts, 'richtig@example.test', 'Passwort-0016', null)->headers->get('Location'));
        $this->assertSame(self::RIGHT, IdentityLinks::accountFor(self::identity()));
        $block = DB::table(IdentityLinks::BLOCKS)->sole();
        $this->assertSame([self::PERSON, null, null], [$block->account_id, $block->released_until, $block->released_to_id], 'das bisherige bleibt gesperrt');
        $this->assertSame(0, DB::table(LinkRequests::TABLE)->count() + DB::table(IdentityLinks::BLOCKED_IDENTITIES)->count());

        $this->assertSame([
            ['identity.redirect_released', self::SECOND, self::PERSON], ['identity.redirect_released', self::SECOND, self::RIGHT],
            ['identity.redirect_agreed', self::THIRD, self::PERSON], ['identity.redirect_agreed', self::THIRD, self::RIGHT],
            ['identity.redirect_confirmed', null, self::PERSON], ['identity.redirect_confirmed', null, self::RIGHT],
        ], $this->events('identity.redirect%'));
        $details = DB::table('security_events')->where('action', 'like', 'identity.redirect%')->pluck('details');
        $this->assertCount(1, $details->map(fn ($d): string => json_decode((string) $d, true)['case'])->unique());
        $this->assertStringNotContainsString(self::RIGHT, (string) json_encode($details), 'kein Eintrag nennt das andere Konto');
    }

    #[DataProvider('badTargets')]
    public function test_unzulaessiges_zielkonto(string $target, ?string $change): void
    {
        $this->unlinked();
        match ($change) {
            'locked' => $this->accounts->locked[] = self::RIGHT,
            'other' => $this->accounts->otherLogin = false,
            'organization' => $this->accounts->sameOrganization = false,
            'linked' => IdentityLinks::link(self::identity('sub-0009'), self::RIGHT),
            default => null,
        };
        $this->assertFails('link_target_refused', fn () => LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', $target));
        $this->assertNull(DB::table(IdentityLinks::BLOCKS)->value('released_until'));
    }

    /** @return array<string, array{string, ?string}> */
    public static function badTargets(): array
    {
        return [
            'eigenes Konto' => [self::SECOND, null], 'dasselbe Konto' => [self::PERSON, null], 'unbekannt' => ['0f1e2d3c-0000-4000-8000-0000000000ff', null],
            'gesperrt' => [self::RIGHT, 'locked'], 'ohne eigenes Anmeldemittel' => [self::RIGHT, 'other'],
            'andere Organisation' => [self::RIGHT, 'organization'], 'schon verknüpft' => [self::RIGHT, 'linked'],
        ];
    }

    /** Die Bedingungen gelten auch noch bei der Zustimmung und beim Verknüpfen; das Konto der Person, die gelöst hat, ist nie Ziel. */
    public function test_zielkonto_wird_erneut_geprueft_und_verfaellt(): void
    {
        $this->unlinked();
        LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', self::FIRST);
        $code = $this->code();
        $this->assertFails('link_target_refused', fn () => LinkManagement::agreeToTarget($this->request(self::THIRD), self::PERSON, 'ident', $code, self::FIRST));

        LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', self::RIGHT);
        LinkManagement::agreeToTarget($this->request(self::THIRD), self::PERSON, 'ident', $code, self::RIGHT);
        $this->accounts->sameOrganization = false;
        $this->assertFails('identity_blocked', fn () => IdentityLinks::link(self::identity(), self::RIGHT));
        $this->accounts->sameOrganization = true;
        CarbonImmutable::setTestNow('2026-12-30T08:00:01Z');
        $this->assertFails('identity_blocked', fn () => IdentityLinks::link(self::identity(), self::RIGHT));
        IdentityLinks::pruneIdentities();
        $this->assertNull(DB::table(IdentityLinks::BLOCKS)->value('released_to_id'));
        $this->assertSame('blocked', IdentityLinks::identityBlock(self::identity()));
    }

    /** VK4 e: Weist das Modul das Zielkonto bei der Bestätigung ab, trägt der Eintrag keine Organisation aus dem Token. */
    public function test_abgewiesenes_zielkonto_ohne_organisation_im_protokoll(): void
    {
        $this->unlinked();
        LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', self::RIGHT);
        $code = $this->code();
        LinkManagement::agreeToTarget($this->request(self::THIRD), self::PERSON, 'ident', $code, self::RIGHT);
        $this->accounts->personLogin = true;
        $organization = '0193a1b2-0000-7000-8000-00000000a001';
        FederatedLogin::complete($this->request(), new Identity('ident', self::ISSUER, 'sub-0001', freshFactor: true, organizationId: $organization), $this->accounts);

        $this->accounts->sameOrganization = false;
        $this->assertFails('identity_blocked', fn () => FederatedLogin::confirm($this->request(), $this->accounts, 'richtig@example.test', 'Passwort-0016', null));
        $refused = DB::table('security_events')->where('action', 'identity.link_refused')->sole();
        $this->assertNull($refused->organization_id);
        $this->assertSame(0, DB::table('security_events')->where('details', 'like', '%'.$organization.'%')->count());

        $this->accounts->sameOrganization = true;
        FederatedLogin::confirm($this->request(), $this->accounts, 'richtig@example.test', 'Passwort-0016', null);
        $this->assertSame($organization, DB::table('security_events')->where('action', 'identity.linked')->sole()->organization_id, 'angenommen: nach AI1');
    }

    public function test_loeschen_eines_kontos_raeumt_auf(): void
    {
        $this->unlinked();
        LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', self::RIGHT);
        $code = $this->code();
        LinkManagement::agreeToTarget($this->request(self::THIRD), self::PERSON, 'ident', $code, self::RIGHT);
        IdentityLinks::forgetAccount(self::FIRST);
        $this->assertSame([self::SECOND], json_decode((string) DB::table(IdentityLinks::BLOCKS)->value('involved_ids'), true));
        IdentityLinks::forgetAccount(self::RIGHT);
        $block = DB::table(IdentityLinks::BLOCKS)->sole();
        $this->assertSame([null, null, 0], [$block->released_until, $block->released_to_id, DB::table(LinkRequests::TABLE)->count()]);
    }

    public function test_ohne_schnittstellen_des_moduls(): void
    {
        $code = $this->released();
        Federation::accountsUsing($plain = new LinkAccounts([
            ['id' => self::PERSON, 'login' => 'a@example.test'], ['id' => self::RIGHT, 'login' => 'r@example.test'],
            ['id' => self::SECOND, 'login' => 'b@example.test', 'privileged' => true], ['id' => self::THIRD, 'login' => 'c@example.test', 'privileged' => true],
        ]));
        $this->assertInstanceOf(ManagesIdentityLinks::class, $plain);
        $this->assertFails('not_configured', fn () => LinkManagement::allowNewAccount($this->request(self::THIRD), self::PERSON, 'ident', $code));
        $this->assertFails('not_configured', fn () => LinkManagement::releaseTo($this->request(self::SECOND), self::PERSON, 'ident', self::RIGHT));
    }

    /** Ohne Seite der Kontoverwaltung soll keine Anfrage entstehen, die niemand bearbeiten kann. */
    public function test_ab_werk_aus(): void
    {
        config(['eduksx.federation.link_requests' => (require __DIR__.'/../../../config/eduksx.php')['federation']['link_requests']]);
        $this->unlinked();
        $this->login();
        $session = [FederatedLogin::SESSION => session(FederatedLogin::SESSION)];
        Auth::forgetUser();
        $page = '/anmelden/extern/verknuepfen';
        $this->withSession($session)->get($page)->assertOk()->assertDontSee(__('eduksx::auth.federation_link_request_submit'));
        $this->post($page.'/anfrage')->assertRedirect();
        $this->assertSame(0, DB::table(LinkRequests::TABLE)->count());
    }

    public function test_seite_zeigt_den_code_einmal(): void
    {
        $this->unlinked();
        $this->login();
        $session = [FederatedLogin::SESSION => session(FederatedLogin::SESSION)];
        Auth::forgetUser();
        $page = '/anmelden/extern/verknuepfen';
        $this->withSession($session)->get($page)->assertOk()->assertSee(__('eduksx::auth.federation_link_request_submit'));
        $this->post($page.'/anfrage')->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee(__('eduksx::auth.federation_link_request_title'))->assertDontSee(__('eduksx::auth.federation_link_request_submit'))->assertSee('role="status"', false);
        $this->get($page)->assertOk()->assertDontSee(__('eduksx::auth.federation_link_request_title'));
        $this->flushSession();
        $this->post($page.'/anfrage')->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE);
        $this->assertSame(1, DB::table(LinkRequests::TABLE)->count());
    }
}

/** Modul mit allen Schnittstellen aus #500. */
final class RequestAccounts extends TestAccounts implements ManagesIdentityLinks, RedirectsLinks, RetiresAccounts
{
    public bool $otherLogin = true;

    public bool $personLogin = true;

    public bool $sameOrganization = true;

    public bool $failRetiring = false;

    /** @var list<string> */
    public array $locked = [];

    /** @var list<string> */
    public array $retired = [];

    /** @var list<array{string, string}> */
    public array $changes = [];

    public function isLocked(Authenticatable $account): bool
    {
        return in_array($account->getAuthIdentifier(), $this->locked, true);
    }

    public function hasOtherLogin(Authenticatable $account, string $provider): bool
    {
        return match ($account->getAuthIdentifier()) {
            '0f1e2d3c-0000-4000-8000-000000000016' => $this->otherLogin,
            '0f1e2d3c-0000-4000-8000-000000000017' => $this->personLogin,
            default => true,
        };
    }

    public function mayManageLinks(Authenticatable $manager, Authenticatable $account): bool
    {
        return (bool) ($manager->privileged ?? false);
    }

    public function endingLink(string $accountId, string $provider): void {}

    public function linkChanged(Authenticatable $account, string $provider, string $change): void
    {
        $this->changes[] = [(string) $account->getAuthIdentifier(), $change];
    }

    public function mayRedirectLink(Authenticatable $previous, Authenticatable $target): bool
    {
        return $this->sameOrganization;
    }

    public function retireAccount(string $accountId): void
    {
        if ($this->failRetiring) {
            throw new RuntimeException('Modul nicht bereit');
        }
        $this->retired[] = $accountId;
    }
}
