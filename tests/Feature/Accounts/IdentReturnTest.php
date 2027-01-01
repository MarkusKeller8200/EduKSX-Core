<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\AccountManagementMail;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Accounts\RequestCheck;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Tests\Feature\Access\BesideAccounts;
use EduKSX\Core\Tests\Feature\Access\BesideIdentTestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionProperty;
use RuntimeException;

/** Rückweg einer Organisation von Ident auf die lokale Anmeldung (KONZEPT-ANMELDUNG AU4, Auflagen 97 bis 100; #632). Nur erfundene Daten. */
final class IdentReturnTest extends BesideIdentTestCase
{
    /** Zweite Organisation, die Ident führt. */
    private const OTHER = '0193a1b2-0000-7000-8000-00000000a003';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['eduksx.federation.mixed_allowed' => true, 'eduksx.account_management.contact' => 'kontrolle@schule.example']);
        BesideAccounts::$ownLogin = fn (string $id): bool => AuthMode::current() === 'local' || AuthMode::returnsToLocal($id);   // wie im Vertrag verlangt (VK5)
        ReturnAccounts::$reasons = [];
        ReturnAccounts::$organizations = [self::ADMIN => self::LED, self::ADMIN2 => self::LED, self::PERSON => self::LED, self::EMERGENCY => self::LED, self::STAFF => self::OTHER];
        $this->app?->bind(ManagedAccounts::class, ReturnAccounts::class);
        foreach (['accounts.lock', 'accounts.view'] as $right) {
            Gate::define($right, fn (): bool => true);
        }
        self::synced(self::OTHER);
        IdentTransitions::connect();   // Ident führt LED und OTHER
        self::mode('federated');
        foreach ([self::ADMIN => 'sub-1', self::ADMIN2 => 'sub-2', self::PERSON => 'sub-3', self::STAFF => 'sub-5'] as $account => $subject) {
            IdentityLinks::link(self::identity($subject), $account);
        }
    }

    protected function tearDown(): void
    {
        ReturnAccounts::$reasons = [];
        ReturnAccounts::$onLock = null;
        BesideAccounts::$ownLogin = null;
        parent::tearDown();
    }

    /** @return array<string, string|bool> */
    private static function decision(string $organization = self::LED): array
    {
        return ['organisation' => $organization, '--auftrag' => 'SL-2026-12', '--feststellung' => 'BETRIEB-2026-7', '--ausfall-seit' => '2026-12-16'];
    }

    private function unlocks(string $account, ?RequestCheck $check = RequestCheck::InPerson, string $by = self::ADMIN): ?string
    {
        $request = Request::create('/konten');
        $session = app('session')->driver('array');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => Federation::accounts()?->find($by));
        StepUp::confirmed($request);
        try {
            app(AccountManagement::class)->unlock($request, $account, $check);
        } catch (ValidationException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** Führt Ident eine Organisation, stellt weder eine einzelne Admin noch der gewöhnliche Befehl auf local zurück (Auflage 98). */
    public function test_way_back_to_local_is_closed_while_ident_leads(): void
    {
        $admin = Federation::accounts()?->find(self::ADMIN) ?? throw new LogicException;
        $request = $this->signedIn(self::ADMIN);
        $request->setUserResolver(fn () => $admin);
        StepUp::confirmed($request);
        try {
            AuthMode::switchTo($request, 'local', $admin);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AuthModeRefused $e) {
            $this->assertSame('organization_led', $e->reason);
        }
        $this->twoPeople('eduksx:anmeldemodus', ['modus' => 'local', '--konto' => self::ADMIN, '--auftrag' => 'GR-1'])->expectsOutputToContain('eduksx:ident-rueckweg')->assertFailed();
        $this->assertSame('federated', AuthMode::current());
        $this->assertSame(2, self::logged('auth.mode_refused'));

        IdentTransitions::release(self::LED);
        IdentTransitions::release(self::OTHER);
        AuthMode::switchTo($request, 'local', $admin);
        $this->assertSame('local', AuthMode::current());
    }

    /** Fünf Arbeitstage, zwei Dokumente, zwei Personen, sonst geschieht nichts. */
    public function test_conditions(): void
    {
        foreach ([
            ['--ausfall-seit' => '2026-12-17'],   // Donnerstag bis Mittwoch: erst vier Arbeitstage
            ['--ausfall-seit' => '16.12.2026'],
            ['--ausfall-seit' => '2026-12-24'],
            ['--eingestellt' => true],            // beides
            ['--feststellung' => ''],
            ['--feststellung' => 'SL-2026-12'],   // derselbe Entscheid
            ['--auftrag' => ''],
            ['organisation' => self::ORG],        // führt Ident nicht
            ['organisation' => 'Schule'],
            ['--abgeglichen' => true],
        ] as $wrong) {
            $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'ab', ...$wrong])->assertFailed();
        }
        config(['eduksx.federation.mixed_allowed' => false]);
        $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'ab'])->expectsOutputToContain('mixed_allowed')->assertFailed();
        config(['eduksx.federation.mixed_allowed' => true]);
        $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'ab'])->expectsOutputToContain('Beantragt')->assertSuccessful();
        $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'ab', '--bestaetigen' => true])->assertFailed();
        $this->assertSame([], ReturnAccounts::$reasons);
        $this->assertSame('federated', AuthMode::current());
        $this->assertNotNull(IdentTransitions::ledSince(self::LED));

        $end = [...self::decision(), '--eingestellt' => true];
        unset($end['--ausfall-seit']);
        $this->twoPeople('eduksx:ident-rueckweg', $end)->assertSuccessful();   // endgültig eingestellt: sofort
        $this->assertStringContainsString('discontinued', (string) DB::table('security_events')->where('action', 'access.organization.returned')->value('details'));
    }

    /** Ganzer Ablauf, solange Ident eine weitere Organisation führt. */
    public function test_one_organization_returns_and_the_other_stays(): void
    {
        $dormant = self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        DormantAssignments::restAccount(self::PERSON);
        ReturnAccounts::$reasons = [self::ADMIN2 => 'left'];
        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->expectsOutputToContain('Anmeldemodus: mixed. Gesperrte Konten: 2, schon vorher gesperrt: 1')->assertSuccessful();

        // alle gesperrt, auch der Austritt behält seinen Grund; Notfallkonto und die andere Organisation bleiben
        $this->assertSame([self::ADMIN2 => 'left', self::ADMIN => 'ident_return', self::PERSON => 'ident_return'], ReturnAccounts::$reasons);
        $this->assertSame('mixed', AuthMode::current());
        $this->assertNotNull(IdentTransitions::ledSince(self::OTHER));
        $this->assertTrue(LocalStanding::isLinked(self::PERSON), 'die Verknüpfung löst erst das Umstellen');
        Mail::assertNotQueued(AccountManagementMail::class);   // Hunderte Mails auf einmal: Die Schule informiert selbst

        // vor dem Abgleich entsperrt niemand, auf keinem Weg
        $server = ['konto' => self::ADMIN, '--organisation' => self::LED, '--aufheben' => true, '--auftrag' => 'SL-2026-13'];
        $this->twoPeople('eduksx:konto-sperre', $server)->expectsOutputToContain('Personalliste')->assertFailed();
        $this->assertStringContainsString('Personalliste', (string) $this->unlocks(self::PERSON, by: self::EMERGENCY));
        $this->twoPeople('eduksx:ident-rueckweg', ['organisation' => self::LED, '--abgeglichen' => true, '--auftrag' => 'SL-2026-14'])->assertSuccessful();
        $this->artisan('eduksx:ident-rueckweg', ['organisation' => self::LED, '--abgeglichen' => true, '--auftrag' => 'SL-2026-14', '--kuerzel' => 'ab'])->assertFailed();
        $this->assertCount(3, ReturnAccounts::$reasons, 'der Abgleich entsperrt niemanden');

        // erste Person: umstellen löst die Verknüpfung, dann entsperren und einsetzen, alles am bestehenden Konto
        $this->twoPeople('eduksx:konto-sperre', $server)->expectsOutputToContain('EduKSX-Ident an')->assertFailed();
        $this->assertSame(1, LinkManagement::unlinkAfterChange(self::ADMIN, LinkManagement::PASSWORD_LOGIN, self::EMERGENCY, serverReference: 'SL-2026-13', sessionsEnded: true));
        $this->twoPeople('eduksx:konto-sperre', $server)->assertSuccessful();
        $this->artisan('eduksx:erster-admin', ['organisation' => self::LED, 'konto' => self::ADMIN, '--auftrag' => 'SL-2026-13', '--kuerzel' => 'ab'])->assertSuccessful();
        $admin = Federation::accounts()?->find(self::ADMIN) ?? throw new LogicException;
        $this->assertTrue(AuthMode::allowsLocal($admin));
        $this->assertTrue(LocalStanding::allows(self::ADMIN));

        // übrige Konten: mit Prüfweg, auf jedem Rang; die ruhende Rolle wirkt nicht von selbst
        $this->assertStringContainsString('EduKSX-Ident an', (string) $this->unlocks(self::PERSON));
        LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::PASSWORD_LOGIN, self::ADMIN, reference: 'SL-2026-15', sessionsEnded: true);
        $this->assertStringContainsString('wie Sie die Anfrage geprüft haben', (string) $this->unlocks(self::PERSON, null));
        $this->assertNull($this->unlocks(self::PERSON));
        $this->assertNotNull(DB::table('access_assignments')->where('id', $dormant)->value('dormant_at'));
        $this->assertSame('dormant', self::shownStatus(self::LED, self::PERSON));

        // Konten der anderen Organisation: weiter nur über Ident
        $staff = Federation::accounts()?->find(self::STAFF) ?? throw new LogicException;
        $this->assertFalse(AuthMode::allowsLocal($staff));
        $this->assertSame([], AuthMode::unlinked(), 'zurückgekehrte Konten deaktiviert die Übergangsfrist nicht');
        foreach (['access.organization.returned', 'access.organization.reconciled', 'access.organization.released', 'auth.mode_changed', 'access.assignment.installed'] as $action) {
            $this->assertSame(1, self::logged($action), $action);
        }
        $this->assertSame(2, self::logged('accounts.unlocked'));
        $entry = (string) DB::table('security_events')->where('action', 'access.organization.returned')->value('details');
        foreach (['SL-2026-12', 'BETRIEB-2026-7', '2026-12-16', 'outage'] as $text) {
            $this->assertStringContainsString($text, $entry);
        }
    }

    /** Kommt Ident zurück, übernimmt kein Token die Organisation; nur die Zuordnung von Hand (MX19). */
    public function test_no_silent_return_to_ident(): void
    {
        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->assertSuccessful();
        self::synced(self::LED);
        AccessState::track(self::LED);
        IdentTransitions::connect();
        $this->assertNull(IdentTransitions::ledSince(self::LED));
        $claims = ['eduksx_org' => self::LED] + self::identClaims('moderation');
        $claims['eduksx_orgs'] = [['id' => self::LED]];
        $claims['eduksx_roles']['organization_id'] = self::LED;
        config(['eduksx.federation.providers.ident.kind' => 'ident']);
        $provider = Federation::provider('ident') ?? throw new LogicException;
        try {
            IdentClaims::assertAccepted($provider, $claims);
            $this->fail('Erwartet: abgewiesen.');
        } catch (FederationFailed $e) {
            $this->assertSame('organization_returned', $e->reason);
            $this->assertTrue($e->refusesAccount());
        }
        $this->assertStringContainsString('noch nicht abgeglichen', self::refused(fn () => IdentTransitions::lead(self::LED, null, count(IdentTransitions::withoutIdent(self::LED))))[0]);
        IdentTransitions::reconciled(self::LED);
        IdentTransitions::lead(self::LED, null, count(IdentTransitions::withoutIdent(self::LED)));
        $this->assertNotNull(IdentTransitions::ledSince(self::LED));
        $this->assertFalse(IdentTransitions::returned(self::LED));
        $this->assertFalse(IdentTransitions::awaitsReconciliation(self::LED));
    }

    /** Letzte Organisation: local. Danach lässt sich nicht auf federated wechseln, solange sie nicht wieder zugeordnet ist. */
    public function test_last_organization_goes_to_local(): void
    {
        IdentTransitions::release(self::OTHER);
        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->expectsOutputToContain('Anmeldemodus: local')->assertSuccessful();
        $this->assertSame('local', AuthMode::current());
        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->expectsOutputToContain('schon vorher gesperrt: 3')->assertSuccessful();   // vor dem Abgleich wiederholbar, z. B. nach dem Zurückspielen
        $this->twoPeople('eduksx:ident-rueckweg', ['organisation' => self::LED, '--abgeglichen' => true, '--auftrag' => 'SL-2026-14'])->assertSuccessful();
        $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'ab'])->expectsOutputToContain('schon wieder lokal')->assertFailed();
        $check = (new ReflectionProperty(AuthMode::class, 'switchCheck'))->getValue();
        $this->assertSame('organization_returned', $check('federated'));
        $this->assertNull($check('local'));
    }

    /** Ident führt die Organisation unter einer anderen ID (MX13): Angegeben wird jene des Moduls, und beide Zeilen enden. */
    public function test_organization_with_another_id_in_ident(): void
    {
        $ident = '0193a1b2-0000-7000-8000-00000000b00b';
        IdentTransitions::release(self::OTHER);
        IdentTransitions::release(self::LED);
        IdentTransitions::lead(self::LED, $ident, count(IdentTransitions::withoutIdent(self::LED)));
        IdentTransitions::seen($ident);   // ein Token nennt die ID aus Ident
        $this->artisan('eduksx:ident-rueckweg', [...self::decision($ident), '--kuerzel' => 'ab'])->expectsOutputToContain(self::LED)->assertFailed();

        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->expectsOutputToContain('Anmeldemodus: local. Gesperrte Konten: 3')->assertSuccessful();
        $this->assertSame([], IdentTransitions::led());
        $this->assertTrue(IdentTransitions::returned($ident));
        $this->assertTrue(IdentTransitions::awaitsReconciliation($ident));
        self::synced($ident);
        IdentTransitions::connect();
        IdentTransitions::seen($ident);
        $this->assertSame([], IdentTransitions::led(), 'kein Token führt sie wieder, auch nicht unter der ID aus Ident');
    }

    /** Ohne Konten, die sich sperren lassen, geschieht nichts. */
    /** Bricht der Lauf mitten in den Konten ab, ist nichts geändert, und derselbe Befehl führt ihn ganz aus (#638). */
    public function test_aborted_run_can_be_repeated(): void
    {
        $done = 0;
        ReturnAccounts::$onLock = function () use (&$done): void {
            if (++$done === 2) {
                throw new RuntimeException('Abbruch');
            }
        };
        $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'ab'])->assertSuccessful()->run();
        try {
            $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'cd', '--bestaetigen' => true])->run();
            $this->fail('Erwartet: Abbruch');
        } catch (RuntimeException $e) {
            $this->assertSame('Abbruch', $e->getMessage());
        }
        $this->assertSame('federated', AuthMode::current());
        $this->assertNotNull(IdentTransitions::ledSince(self::LED));
        $this->assertSame([0, 0], [self::logged('accounts.locked'), self::logged('access.organization.returned')]);

        ReturnAccounts::$reasons = [];   // im Modul eine Datenbank: Sie ging mit der Transaktion zurück
        ReturnAccounts::$onLock = null;
        $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'cd', '--bestaetigen' => true])->expectsOutputToContain('Zurückgeführt')->assertSuccessful()->run();
        $this->assertSame('mixed', AuthMode::current());
        $this->assertSame(3, self::logged('accounts.locked'));
    }

    public function test_nothing_happens_without_accounts(): void
    {
        config(['eduksx.ident_reconciliation.per_account' => true]);
        $this->artisan('eduksx:ident-rueckweg', [...self::decision(), '--kuerzel' => 'ab'])->expectsOutputToContain('per_account')->assertFailed();
        $check = (new ReflectionProperty(AuthMode::class, 'switchCheck'))->getValue();
        $this->assertSame('exit_on_server', $check('local'), 'ohne Rückweg bleibt der Notausgang auf dem Server (AU4)');
        config(['eduksx.ident_reconciliation.per_account' => false]);
        $this->assertSame('organization_led', $check('local'));
        ReturnAccounts::$organizations = [];
        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->expectsOutputToContain('kein Konto')->assertFailed();
        $this->assertSame('federated', AuthMode::current());
        $this->assertNotNull(IdentTransitions::ledSince(self::LED));
    }

    /** Vor dem Abgleich meldet sich niemand lokal an, auch wenn die Sperre eines Kontos auf anderem Weg fiel; danach nur mit Prüfweg. */
    public function test_open_reconciliation_blocks_every_login(): void
    {
        IdentTransitions::release(self::OTHER);
        ReturnAccounts::$reasons = [self::ADMIN2 => 'left'];
        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->assertSuccessful();
        app(ManagedAccounts::class)->unlock(self::ADMIN2);   // z. B. ein Lauf oder eine Sicherung
        $accounts = Federation::accounts() ?? throw new LogicException;
        $second = $accounts->find(self::ADMIN2) ?? throw new LogicException;
        $this->assertSame('local', AuthMode::current());
        $this->assertFalse(AuthMode::allowsLocal($second));
        $this->assertTrue(AuthMode::allowsLocal($accounts->find(self::EMERGENCY) ?? throw new LogicException));
        $this->twoPeople('eduksx:ident-rueckweg', ['organisation' => self::LED, '--abgeglichen' => true, '--auftrag' => 'SL-2026-14'])->assertSuccessful();
        $this->assertFalse(AuthMode::allowsLocal($second), 'noch verknüpft: zuerst Identität prüfen und umstellen');
        LinkManagement::unlinkAfterChange(self::ADMIN2, LinkManagement::PASSWORD_LOGIN, self::EMERGENCY, reference: 'SL-2026-16', sessionsEnded: true);
        $this->assertTrue(AuthMode::allowsLocal($second));

        // schon vorher gesperrt: Prüfweg wie bei jedem anderen Konto
        ReturnAccounts::$reasons = [self::PERSON => 'left'];
        LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::PASSWORD_LOGIN, self::EMERGENCY, reference: 'SL-2026-15', sessionsEnded: true);
        $this->assertStringContainsString('wie Sie die Anfrage geprüft haben', (string) $this->unlocks(self::PERSON, null, self::EMERGENCY));
    }

    /** Ein Konto mit Rechten in einer weiteren Organisation ist nur in dieser gesperrt (Auflage 99). */
    public function test_account_in_another_organization_is_locked_only_here(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        self::insert(self::ORG, self::ADMIN2, 'pedagogy.teacher');
        ReturnAccounts::$reasons = [self::ADMIN2 => 'left'];
        $this->twoPeople('eduksx:ident-rueckweg', self::decision())->expectsOutputToContain('nur in dieser Organisation gesperrt: 1')->assertSuccessful();
        $this->assertArrayNotHasKey(self::PERSON, ReturnAccounts::$reasons);
        $this->assertTrue(AccessState::isBlocked(self::LED, AccessState::ACCOUNT, self::PERSON));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->assertTrue(AccessState::isBlocked(self::LED, AccessState::ACCOUNT, self::ADMIN2), 'auch ein schon gesperrtes Konto');
        $lift = ['organisation' => self::LED, 'konto' => self::PERSON, '--auftrag' => 'SL-2026-13'];
        $this->twoPeople('eduksx:sperre-aufheben', $lift)->expectsOutputToContain('Personalliste')->assertFailed();
        self::insert(self::LED, self::STAFF, 'org_admin');
        DB::table(Federation::TABLE)->where('account_id', self::STAFF)->delete();
        ReturnAccounts::$organizations[self::STAFF] = self::LED;
        DB::table('access_ident_transitions')->where('organization_id', self::LED)->update(['reconciled_at' => now()]);
        $this->assertTrue(LocalStanding::allows(self::STAFF));
        DB::table('access_ident_transitions')->where('organization_id', self::LED)->update(['reconciled_at' => null]);
        $this->assertFalse(LocalStanding::allows(self::STAFF), 'vor dem Abgleich vergibt und öffnet niemand');
        try {
            AccessLocks::resumeAccount(self::LED, self::PERSON, self::STAFF);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AccessLockRefused) {
        }
        DB::table('access_ident_transitions')->where('organization_id', self::LED)->update(['reconciled_at' => now()]);
        $this->twoPeople('eduksx:sperre-aufheben', $lift)->assertSuccessful();
    }
}

/** Kontomodell des Moduls über {@see BesideAccounts}. */
final class ReturnAccounts implements ManagedAccounts
{
    /** @var array<string, string> gesperrtes Konto → Grund */
    public static array $reasons = [];

    /** @var array<string, string> */
    public static array $organizations = [];

    /** @var (Closure(string): void)|null was das Modul beim Sperren in seine Datenbank schreibt */
    public static ?Closure $onLock = null;

    public function organizationId(Authenticatable $actor): ?string
    {
        return self::$organizations[$actor->getAuthIdentifier()] ?? null;
    }

    public function isActive(Authenticatable $actor): bool
    {
        return ! isset(self::$reasons[$actor->getAuthIdentifier()]);
    }

    public function accounts(?string $organizationId): iterable
    {
        foreach (array_keys(self::$organizations, $organizationId, true) as $id) {
            yield $this->account($id, $organizationId) ?? throw new LogicException;
        }
    }

    public function hasRight(string $accountId, string $right, ?string $organizationId): bool
    {
        return false;
    }

    public function account(string $accountId, ?string $organizationId): ?ManagedAccount
    {
        return (self::$organizations[$accountId] ?? null) === $organizationId ? new ManagedAccount($accountId, $organizationId, 'Test', 'test@schule.example', [], isset(self::$reasons[$accountId]),
            self::$reasons[$accountId] ?? null, true, false, Federation::accounts()?->find($accountId)->emergency ?? false, true) : null;
    }

    public function compareRights(Authenticatable $actor, string $accountId): int
    {
        return 1;
    }

    public function isLastAdministrator(string $accountId, ?string $organizationId): bool
    {
        return false;
    }

    public function lock(string $accountId, string $reason): void
    {
        if (self::$onLock !== null) {
            (self::$onLock)($accountId);
        }
        self::$reasons[$accountId] = $reason;
        BesideAccounts::$locked[$accountId] = null;
    }

    public function unlock(string $accountId): void
    {
        unset(self::$reasons[$accountId], BesideAccounts::$locked[$accountId]);
    }

    public function clearSecondFactor(string $accountId): void {}

    public function verifyPassword(string $accountId, string $password): bool
    {
        return false;
    }

    public function passwordResetByLinkAt(string $accountId): ?DateTimeInterface
    {
        return null;
    }

    public function addressChangedByOtherAt(string $accountId): ?DateTimeInterface
    {
        return CarbonImmutable::now();
    }
}
