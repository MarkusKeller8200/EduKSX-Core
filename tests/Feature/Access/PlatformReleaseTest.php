<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\EmergencyAccountSetup;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Access\PlatformCutover;
use EduKSX\Core\Access\PlatformRelease;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\Events\AuthModeChanged;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Weg zum Wechsel zu Ident (EduKSX-Architektur KONZEPT-ROLLEN §8p PE1 bis PE3, PE7; F139; #563). Alle Werte erfunden. */
final class PlatformReleaseTest extends BesideIdentTestCase
{
    private const ORDER = 'GS-2026-563';

    private const COMMAND = 'eduksx:ident-wechsel';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access_admin.enabled', true);
        $app['config']->set('app.locale', 'de');
        $app['config']->set('eduksx.access_admin.middleware', ['web']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['eduksx.federation.emergency_contacts' => 'technik@schule.example, leitung@schule.example', 'eduksx.commands.contact' => 'betrieb@schule.example', 'mail.default' => 'smtp']);
        $accounts = new CoreEmergencyAccounts(array_combine([self::ADMIN, self::ADMIN2, self::PERSON], array_map(
            fn (string $id): array => ['id' => $id, 'password' => 'x', 'privileged' => true, 'external' => true], [self::ADMIN, self::ADMIN2, self::PERSON])));
        Federation::accountsUsing($accounts);
        IdentTransitions::connect();
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        parent::tearDown();
    }

    /** PE3 b, PE8: bestätigt am Token, mit Wartefrist und frischem Faktor; gespeichert sind nur Konto und Zeitpunkt. */
    public function test_confirmation(): void
    {
        IdentityLinks::link(self::identity(), self::ADMIN);
        self::platformRole(self::PERSON, 'platform_admin');
        $this->signedIn(self::PERSON);
        self::refused(fn () => PlatformRelease::confirm(self::PERSON, true));   // lokale Rolle zählt nicht

        $this->identSession(self::ADMIN, 'user_admin');
        self::refused(fn () => PlatformRelease::confirm(self::ADMIN, true));
        $this->identSession(self::ADMIN, 'platform_admin', since: '2026-12-20');
        $this->assertTrue(PlatformRelease::status(self::ADMIN)['too_new'] ?? null);
        self::refused(fn () => PlatformRelease::confirm(self::ADMIN, true));   // noch keine 7 Tage
        $this->identSession(self::ADMIN, 'platform_admin', since: null);
        self::refused(fn () => PlatformRelease::confirm(self::ADMIN, true));   // ohne Tag im Token
        $this->identSession(self::ADMIN, 'platform_admin');
        self::refused(fn () => PlatformRelease::confirm(self::ADMIN, false));   // ohne frischen Faktor
        PlatformRelease::confirm(self::ADMIN, true);
        PlatformRelease::confirm(self::ADMIN, true);
        $this->assertSame(1, PlatformRelease::operators());   // dieselbe Person zählt einmal

        $row = (array) DB::table(PlatformRelease::TABLE)->sole();
        $this->assertSame('2026-12-30 08:00:00', $row['expires_at']);
        $this->assertSame(['operator', self::ADMIN, null], [$row['kind'], $row['account_id'], $row['mode']]);
        $entry = DB::table(SecurityLog::table())->where('action', 'access.cutover.confirmed')->where('result', 'ok')->first();
        $this->assertSame(self::ADMIN, $entry?->actor_id);
        $this->assertStringNotContainsString('sub-1', json_encode([$row, $entry], JSON_THROW_ON_ERROR));
    }

    /** PE3 b: 7 Tage; sofort weg bei Sperre, Entzug, gelöster Verknüpfung; bei veraltetem Stand zählt keine. */
    public function test_confirmation_ends(): void
    {
        $valid = function (): int {
            DB::table(PlatformRelease::TABLE)->delete();
            self::releaseSwitch('mixed', self::ADMIN, self::ADMIN2);

            return PlatformRelease::operators();
        };
        $this->assertSame(2, $valid());
        DB::table('access_states')->where('organization_id', AccessState::PLATFORM)->update(['synced_at' => now('UTC')->subMinutes(10)]);
        $this->assertSame(0, PlatformRelease::operators());
        self::synced(AccessState::PLATFORM);
        $this->assertSame(2, PlatformRelease::operators());

        CarbonImmutable::setTestNow('2026-12-24T08:00:00Z');
        self::synced(AccessState::PLATFORM);
        $this->fromIdent('account', 'sub-'.self::ADMIN, 'locked', 2);
        $this->assertSame(1, PlatformRelease::operators());
        $this->fromIdent('assignment', 'p-99', 'revoked', 3);
        $this->assertSame(0, PlatformRelease::operators());
        $this->assertSame(0, DB::table(PlatformRelease::TABLE)->where('kind', 'operator')->count());   // sofort gelöscht, nicht erst stündlich

        CarbonImmutable::setTestNow('2026-12-25T08:00:00Z');
        self::synced(AccessState::PLATFORM);
        $this->assertSame(1, $valid());   // das gesperrte Konto bleibt draussen
        IdentityLinks::unlink(self::identity('sub-'.self::ADMIN2));
        $this->assertSame(0, DB::table(PlatformRelease::TABLE)->where('account_id', self::ADMIN2)->count());
        AccountReferences::forget(self::ADMIN);
        $this->assertSame(0, DB::table(PlatformRelease::TABLE)->where('kind', 'operator')->count());

        CarbonImmutable::setTestNow('2027-01-01T08:00:00Z');
        $this->assertSame(1, PlatformRelease::prune());
        $this->assertSame(0, DB::table(PlatformRelease::TABLE)->count());
    }

    /** PE3 b: Der volle Stand nennt auch alte Entzüge; nur neue lassen Bestätigungen verfallen. Eine Sperre bleibt auch nach dem Aufheben ein Grund. */
    public function test_full_state_and_unlocking(): void
    {
        $this->fromIdent('assignment', 'p-77', 'revoked', 2);
        self::releaseSwitch('mixed', self::ADMIN, self::ADMIN2);
        CarbonImmutable::setTestNow('2026-12-24T03:40:00Z');
        $entry = fn (string $id, int $version): array => ['kind' => 'assignment', 'effect' => 'revoked', 'id' => $id, 'security_version' => $version, 'effective_at' => '2026-12-20T08:00:00Z'];
        $state = fn (int $version, array $entries): array => ['context' => 'platform', 'module' => 'glossary', 'security_version' => $version, 'configuration_version' => '1',
            'generated_at' => '2026-12-24T03:40:00Z', 'complete' => true, 'entries' => $entries];
        $this->assertTrue(AccessState::applyState($state(2, [$entry('p-77', 2)])));
        PlatformRelease::prune();
        $this->assertSame(2, PlatformRelease::operators());
        $this->assertTrue(AccessState::applyState($state(3, [$entry('p-77', 2), $entry('p-78', 3)])));
        $this->assertSame(0, PlatformRelease::operators());

        DB::table(PlatformRelease::TABLE)->delete();
        self::releaseSwitch('mixed', self::ADMIN, self::ADMIN2);
        $this->fromIdent('account', 'sub-'.self::ADMIN, 'locked', 4);
        $this->fromIdent('account', 'sub-'.self::ADMIN, 'unlocked', 5);
        AccessState::record(AccessState::PLATFORM, 'account', 'locked', self::ADMIN2);
        AccessState::record(AccessState::PLATFORM, 'account', 'unlocked', self::ADMIN2);
        $this->assertSame(0, PlatformRelease::operators());
    }

    /** PE2: Der Befehl bricht ohne Voraussetzung ab, zeigt was ruht und bleibt, und gibt erst zu zweit frei. */
    public function test_release_command(): void
    {
        self::platformRole(self::PERSON, 'moderation');
        self::platformRole(self::PERSON, 'user_admin');
        $arguments = ['modus' => 'mixed', '--auftrag' => self::ORDER];
        $this->artisan(self::COMMAND, [...$arguments, '--kuerzel' => 'ab'])->expectsOutputToContain('Es fehlen Bestätigungen')->assertFailed();
        self::releaseSwitch('mixed', self::ADMIN, self::ADMIN2);
        DB::table(PlatformRelease::TABLE)->where('kind', 'release')->delete();
        $this->artisan(self::COMMAND, [...$arguments, '--kuerzel' => 'ab'])->expectsOutputToContain('beide Notfallkonten')->assertFailed();
        $this->emergency();
        $this->assertSame(2, DB::table(SecurityLog::table())->where('action', 'access.command.denied')->count());
        $this->assertSame(1, Artisan::call(self::COMMAND, ['modus' => 'mixed', '--kuerzel' => 'ab']));   // ohne Auftrag
        $this->assertStringNotContainsString(self::PERSON, Artisan::output());   // die Liste erst nach dem Nachweis
        $this->assertSame(2, Artisan::call(self::COMMAND, ['modus' => 'local', '--auftrag' => self::ORDER, '--kuerzel' => 'ab']));

        $this->assertSame(0, Artisan::call(self::COMMAND, [...$arguments, '--kuerzel' => 'ab']));
        $output = Artisan::output();
        $this->assertStringContainsString("Mit dem Wechsel ruhen:\n  user_admin (1): ".self::PERSON, $output);
        $this->assertStringContainsString("Es bleiben:\n  moderation (1): ".self::PERSON, $output);
        $this->assertSame(PlatformRelease::RELEASE_MISSING, PlatformRelease::refusal('mixed'));   // eine Person genügt nie, auch nicht in der Entwicklung
        $this->assertSame(1, Artisan::call(self::COMMAND, [...$arguments, '--kuerzel' => 'ab', '--bestaetigen' => true]));
        $this->assertSame(0, Artisan::call(self::COMMAND, [...$arguments, '--kuerzel' => 'cd', '--bestaetigen' => true]));
        $this->assertNull(PlatformRelease::refusal('mixed'));
        $this->assertSame(PlatformRelease::RELEASE_MISSING, PlatformRelease::refusal('federated'));   // gilt nur für den freigegebenen Modus

        $entry = DB::table(SecurityLog::table())->where('action', 'access.cutover.released')->sole();
        $this->assertSame(self::ORDER, $entry->reason);
        $this->assertStringContainsString('user_admin: 1', (string) $entry->details);
        $this->assertStringNotContainsString(self::PERSON, (string) $entry->details);
        CarbonImmutable::setTestNow('2026-12-30T08:00:00Z');
        self::synced(AccessState::PLATFORM);
        $this->assertNotNull(PlatformRelease::refusal('mixed'));   // nach 7 Tagen verfallen
    }

    /** PE2, PE3: Die Oberfläche weist den Wechsel ohne Freigabe und ohne zwei bestätigte Betriebsrollen ab; danach ist alles gelöscht. */
    public function test_switch_needs_the_release(): void
    {
        $this->emergency();
        IdentityLinks::link(self::identity(), self::ADMIN);
        $switch = function (): ?string {
            $request = $this->signedIn(self::ADMIN);
            $request->setUserResolver(fn () => Federation::accounts()?->find(self::ADMIN));
            FederatedLogin::complete($request, self::identity(), Federation::accounts() ?? throw new \LogicException);
            StepUp::confirmed($request);
            try {
                AuthMode::switchTo($request, 'mixed', Federation::accounts()?->find(self::ADMIN) ?? throw new \LogicException);
            } catch (AuthModeRefused $e) {
                return $e->reason;
            }

            return null;
        };
        config(['eduksx.federation.mixed_allowed' => true]);
        $this->assertSame('operators_missing', $switch());
        self::releaseSwitch('mixed', self::ADMIN);
        $this->assertSame('operators_missing', $switch());
        DB::table(PlatformRelease::TABLE)->delete();
        self::releaseSwitch('federated', self::ADMIN, self::ADMIN2);
        $this->assertSame('release_missing', $switch());
        DB::table(PlatformRelease::TABLE)->delete();
        self::releaseSwitch('mixed', self::ADMIN, self::ADMIN2);
        $local = self::platformRole(self::PERSON, 'platform_admin');
        $this->assertNull($switch());
        $this->assertSame('mixed', AuthMode::current());
        $this->assertSame(0, DB::table(PlatformRelease::TABLE)->count());
        $this->assertNotNull(DB::table(PlatformAssignments::TABLE)->where('id', $local)->value('dormant_at'));
        $this->assertFalse(PlatformRelease::applies());
    }

    /** Ohne lokalen Teil neben Ident oder ohne Betriebsrolle im Manifest braucht es keine Freigabe. */
    public function test_no_release_without_local_platform_roles(): void
    {
        $this->assertNotNull(PlatformRelease::refusal('mixed'));
        config(['eduksx.access_state.local_with_ident' => false]);
        $this->assertNull(PlatformRelease::refusal('mixed'));
        config(['eduksx.access_state.local_with_ident' => true, 'eduksx.access_platform.operator_role' => null]);
        $this->assertNull(PlatformRelease::refusal('mixed'));
        $this->artisan(self::COMMAND, ['modus' => 'mixed'])->expectsOutputToContain('keine Freigabe')->assertSuccessful();
    }

    /** PE3: Ein Konto mit lokaler Betriebsrolle verknüpft sich erst, wenn sein eigenes Token die Betriebsrolle nennt. */
    public function test_linking_an_operator(): void
    {
        self::platformRole(self::ADMIN, 'platform_admin');
        self::platformRole(self::PERSON, 'moderation');
        try {
            IdentityLinks::link(self::identity(), self::ADMIN);
            $this->fail('Ohne Betriebsrolle aus Ident.');
        } catch (FederationFailed $e) {
            $this->assertSame('operator_role_missing', $e->reason);
            $this->assertStringContainsString('Betriebsrolle', $e->message());
        }
        $this->assertCount(1, PlatformAssignments::effective(self::ADMIN));
        IdentityLinks::link(self::identity('sub-3'), self::PERSON);   // andere Rollen hindern nicht
        IdentityLinks::link(self::identity()->withPlatformOperator(true), self::ADMIN);
        $this->assertSame([], PlatformAssignments::effective(self::ADMIN));
        CarbonImmutable::setTestNow('2027-01-22T08:00:00Z');   // danach wirkt lokal keine mehr
        self::platformRole(self::ADMIN2, 'platform_admin');
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN2);
    }

    /** PE3: Auch eine gesperrte oder nach dem Zurückspielen angehaltene Betriebsrolle zählt; vor dem Anschluss warnt die Prüfung der Anmeldung. */
    public function test_linking_with_a_suspended_role(): void
    {
        $id = self::platformRole(self::ADMIN, 'platform_admin');
        DB::table(PlatformAssignments::TABLE)->where('id', $id)->update(['state' => 'suspended']);
        try {
            IdentityLinks::link(self::identity(), self::ADMIN);
            $this->fail('Ohne Betriebsrolle aus Ident.');
        } catch (FederationFailed $e) {
            $this->assertSame('operator_role_missing', $e->reason);
        }
        $this->assertSame(0, PlatformAssignments::linkedOperators());
        config(['eduksx.access_state.ident_url' => null]);
        IdentityLinks::link(self::identity(), self::ADMIN);
        $this->assertSame(1, PlatformAssignments::linkedOperators());
    }

    /** PE3: Eine Bestätigung gilt nie länger als die Rolle in Ident. */
    public function test_confirmation_ends_with_the_role(): void
    {
        CarbonImmutable::setTestNow('2027-06-28T08:00:00Z');
        DB::table('access_ident_transitions')->update(['started_at' => '2027-06-20 08:00:00']);
        self::synced(AccessState::PLATFORM);
        IdentityLinks::link(self::identity(), self::ADMIN);
        $this->identSession(self::ADMIN, 'platform_admin');
        PlatformRelease::confirm(self::ADMIN, true);
        $this->assertSame('2027-06-30 22:00:00', DB::table(PlatformRelease::TABLE)->value('expires_at'));
    }

    /** PE3: Was das Token sagt: nur die eigene, geltende Betriebsrolle einer Person, bei aktuellem Stand von Ident. */
    public function test_token_names_the_operator_role(): void
    {
        $this->assertTrue(IdentClaims::namesOperator(self::identClaims('platform_admin'), 'client-1'));
        $this->assertFalse(IdentClaims::namesOperator(self::identClaims('user_admin'), 'client-1'));
        $this->assertFalse(IdentClaims::namesOperator(self::identClaims('platform_admin'), 'client-9'));
        $this->assertFalse(IdentClaims::namesOperator(['sub' => 'sub-1'], 'client-1'));
        CarbonImmutable::setTestNow('2026-12-23T08:10:00Z');
        $this->assertFalse(IdentClaims::namesOperator(self::identClaims('platform_admin'), 'client-1'));
        self::synced(AccessState::PLATFORM);
        $this->fromIdent('assignment', 'p-4', 'revoked', 2);
        $this->assertFalse(IdentClaims::namesOperator(self::identClaims('platform_admin'), 'client-1'));
    }

    /** PE1: Im Übergang setzt der Befehl die Betriebsrolle, solange weniger als zwei wirken; danach und für verknüpfte Konten nicht. */
    public function test_operator_by_command_during_the_transition(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        self::refused(fn () => PlatformAssignments::installOperator(self::PERSON, self::ORDER));
        PlatformAssignments::installOperator(self::ADMIN, self::ORDER);
        $this->assertTrue(PlatformAssignments::operatesLocally(self::ADMIN));
        self::refused(fn () => PlatformAssignments::installOperator(self::ADMIN, self::ORDER));
        CarbonImmutable::setTestNow('2027-01-22T08:00:00Z');
        self::refused(fn () => PlatformAssignments::installOperator(self::ADMIN2, self::ORDER));   // Stichtag erreicht
        CarbonImmutable::setTestNow('2026-12-23T08:00:00Z');
        PlatformAssignments::installOperator(self::ADMIN2, self::ORDER);
        DB::table('identity_links')->delete();
        self::refused(fn () => PlatformAssignments::installOperator(self::PERSON, self::ORDER));   // zwei wirken
    }

    /** PE7: Rückweg. Nach dem Austragen von Ident und dem Lösen setzt der Befehl die Betriebsrolle neu; die ruhende bleibt ruhend. */
    public function test_way_back(): void
    {
        $old = self::platformRole(self::ADMIN, 'platform_admin');
        IdentityLinks::link(self::identity()->withPlatformOperator(true), self::ADMIN);
        self::mode('mixed');
        event(new AuthModeChanged('local', 'mixed', null));
        self::mode('local');
        config(['eduksx.access_state.ident_url' => null]);
        IdentityLinks::unlink(self::identity());
        $this->assertSame([], PlatformAssignments::effective(self::ADMIN));
        PlatformAssignments::installOperator(self::ADMIN, self::ORDER);
        $this->assertCount(1, PlatformAssignments::effective(self::ADMIN));
        $this->assertNotNull(DB::table(PlatformAssignments::TABLE)->where('id', $old)->value('dormant_at'));
    }

    /** PE4: Sind die Voraussetzungen erfüllt, warnt das Modul nicht. */
    public function test_no_warning_when_everything_is_ready(): void
    {
        $this->emergency();
        CarbonImmutable::setTestNow('2027-01-15T08:00:00Z');
        self::synced(AccessState::PLATFORM);
        self::releaseSwitch('mixed', self::ADMIN, self::ADMIN2);
        $this->assertFalse(PlatformCutover::remind());
        DB::table(PlatformRelease::TABLE)->where('account_id', self::ADMIN2)->delete();
        $this->assertTrue(PlatformCutover::remind());
    }

    /** Seite «Plattformbetrieb»: Knopf nur mit Betriebsrolle aus Ident, Bestätigung mit frischem Faktor. */
    public function test_page(): void
    {
        AccessAdmin::using(fn (Request $request): array => ['account' => self::ADMIN]);
        IdentityLinks::link(self::identity(), self::ADMIN);
        $this->app['events']->listen(RouteMatched::class, function ($event): void {
            $event->request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('platform_admin', since: '2026-12-01'));
        });
        $this->actingAs(new GenericUser(['id' => self::ADMIN, 'remember_token' => null]));
        $url = route('eduksx.access.platform.ident');
        $this->withSession([Federation::SESSION_PROVIDER => 'ident'])->post($url)->assertRedirect()->assertSessionHasErrors('schritt');
        $this->assertSame(0, PlatformRelease::operators());
        $session = [Federation::SESSION_PROVIDER => 'ident', StepUp::SESSION => now()->getTimestamp()];
        $this->withSession($session)->get(route('eduksx.access.platform'))->assertOk()->assertSee('Bestätigt: 0 von 2.')->assertSee('Ich bestätige meine Betriebsrolle aus EduKSX-Ident');
        $this->withSession($session)->post($url)->assertRedirect(route('eduksx.access.platform'))->assertSessionHasNoErrors();
        $this->assertSame(1, PlatformRelease::operators());
        $this->withSession($session)->get(route('eduksx.access.platform'))->assertSee('Bestätigt: 1 von 2.')->assertSee('Bestätigung erneuern');
    }

    /** PP5: Wer früher lokal das Protokoll der Plattform las, bestätigt keine Betriebsrolle. */
    public function test_separation(): void
    {
        self::platformRole(self::ADMIN, PlatformAudit::ROLE);
        IdentityLinks::link(self::identity(), self::ADMIN);
        $this->identSession(self::ADMIN, 'platform_admin');
        $this->assertNotSame([], self::refused(fn () => PlatformRelease::confirm(self::ADMIN, true)));
    }

    private function identSession(string $account, string $role, string $subject = 'sub-1', ?string $since = '2026-12-01'): void
    {
        $this->signedIn($account, 'ident')->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim($role, $subject, $since));
    }

    private function emergency(): void
    {
        foreach ([1, 2] as $number) {
            EmergencyAccountSetup::store($number, EmergencyAccountSetup::credentials($number), 1, self::ORDER);
        }
    }

    private function fromIdent(string $kind, string $id, string $effect, int $version): void
    {
        $this->assertSame(AccessState::APPLIED, AccessState::applyEvent(['context' => 'platform', 'module' => 'glossary', 'security_version' => $version, 'changes' => [['kind' => $kind, 'id' => $id, 'effect' => $effect]]]));
    }
}
