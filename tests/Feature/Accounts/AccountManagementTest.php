<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\AccountManagementMail;
use EduKSX\Core\Accounts\AccountRank;
use EduKSX\Core\Accounts\FactorReset;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Accounts\RequestCheck;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Benutzerverwaltung (#95, KONZEPT-ANMELDUNG §3c, §3d PP6, §5). Nur erfundene Daten (R14). */
final class AccountManagementTest extends TestCase
{
    use RefreshDatabase;

    private const ORG_A = '0193a1b2-0000-7000-8000-0000000000aa';

    private const ORG_B = '0193a1b2-0000-7000-8000-0000000000bb';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'account-management', 'passkeys'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.account_management.contact', 'kontrolle@schule.example');
        $app['config']->set('eduksx.access', [
            'abilities' => ['accounts.view' => ['scope_action' => 'admin'], 'accounts.lock' => ['scope_action' => 'admin'], 'accounts.reset_factor' => ['scope_action' => 'admin'],
                'reports.read' => ['scope_action' => 'read', 'class' => 'privileged']],
            'roles' => ['reader' => [], 'head' => ['reports.read'], 'viewer' => ['accounts.view'], 'helpdesk' => ['accounts.view', 'accounts.lock', 'accounts.reset_factor'],
                'admin' => ['accounts.view', 'accounts.lock', 'accounts.reset_factor']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow($now = CarbonImmutable::parse('2026-12-23T08:00:00Z'));
        $this->travelTo($now);
        Schema::create('am_users', function (Blueprint $t) {
            $t->string('id', 64)->primary();   // ein Modul darf andere Kennungen führen
            $t->string('email');
            $t->string('role', 20);
            $t->uuid('organization_id')->nullable();
            $t->string('password')->default('geheim');
            $t->boolean('privileged')->default(false);
            $t->boolean('emergency')->default(false);
            $t->boolean('unlockable')->default(true);
            $t->string('lock_reason')->nullable();
            $t->string('totp')->nullable();
            $t->integer('sessions')->default(1);
            $t->timestamp('password_link_at')->nullable();
            $t->timestamp('address_changed_at')->nullable();
        });
        $this->app->bind(ManagedAccounts::class, AmAccounts::class);
        AmAccounts::$leak = false;
        AmAccounts::$old = false;
        Abilities::registerGates(fn (AmUser $u): array => [$u->role]);
        Mail::fake();
    }

    /** ZF11, #626: Ab Rang 2 geht es ohne Prüfweg nicht weiter; im Protokoll steht nur dieser Wert. */
    public function test_request_check_for_protected_accounts(): void
    {
        $first = $this->user(1, 'admin');
        $second = $this->user(2, 'admin');
        $head = $this->user(3, 'head');
        $reader = $this->user(4, 'reader');
        $ask = 'wie Sie die Anfrage geprüft haben';
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($first), $head->id), $ask);
        $this->assertDatabaseCount('account_factor_resets', 0);
        $this->assertSame('pending', $this->service()->resetFactor($this->as($first), $head->id, check: RequestCheck::CallBack)['status']);
        $this->service()->lock($this->as($first), $head->id, 'suspected_misuse');
        $this->assertDenied(fn () => $this->service()->unlock($this->as($second), $head->id), $ask);
        $this->assertNotNull($head->refresh()->lock_reason);
        $this->service()->unlock($this->as($second), $head->id, RequestCheck::InPerson);
        $this->assertDenied(fn () => $this->service()->requestChecked($this->as($first), $head->id, null), $ask);
        $this->service()->requestChecked($this->as($first), $head->id, RequestCheck::InPerson);

        // Rang 1: keine Frage, und eine Angabe steht nicht im Protokoll
        $this->service()->requestChecked($this->as($first), $reader->id, null);
        $this->service()->resetFactor($this->as($first), $reader->id);
        $this->service()->lock($this->as($first), $reader->id, 'left');
        $this->service()->unlock($this->as($first), $reader->id, RequestCheck::CallBack);

        $checks = DB::table('security_events')->where('details', 'like', '%"check"%')->orderBy('id')->get()->map(fn ($e): array => [$e->action, json_decode((string) $e->details, true)['check']])->all();
        $this->assertSame([['accounts.factor_reset_requested', 'call_back'], ['accounts.unlocked', 'in_person'], ['accounts.request_checked', 'in_person']], $checks);
        $this->assertSame(3, DB::table('security_events')->where('action', 'accounts.check_missing')->where('result', 'denied')->count());
        $this->assertSame('Persönlich vor Ort', RequestCheck::InPerson->label());
        foreach (['en', 'fr', 'it'] as $locale) {
            foreach (RequestCheck::cases() as $check) {
                $this->assertTrue(app('translator')->hasForLocale('eduksx::auth.request_check_'.$check->value, $locale));
            }
        }
    }

    /** Der Host der Anfrage steht nie in der Mail. */
    public function test_link_nennt_die_eingerichtete_adresse(): void
    {
        config(['app.url' => 'https://modul.schule.example/']);
        URL::forceRootUrl('https://fremd.example');
        $this->service()->resetFactor($this->as($this->user(1, 'admin')), $this->user(2, 'reader')->id);
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind !== 'reset' || str_starts_with((string) $m->url, 'https://modul.schule.example/konto/zweiter-faktor/'));
    }

    /** @param  array<string, mixed>  $values */
    private function user(int $n, string $role, ?string $org = self::ORG_A, array $values = []): AmUser
    {
        $user = new AmUser;
        $user->forceFill([...['id' => sprintf('0193a1b2-0000-7000-8000-%012d', $n), 'role' => $role, 'organization_id' => $org, 'email' => "person{$n}@schule.example", 'totp' => 'alt'], ...$values])->save();

        return $user;
    }

    private function as(AmUser $user, bool $fresh = true): Request
    {
        $request = Request::create('/verwaltung/konten');
        $session = app('session')->driver('array');
        $session->flush();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): AmUser => $user);
        if ($fresh) {
            StepUp::confirmed($request);
        }

        return $request;
    }

    private function service(): AccountManagement
    {
        return app(AccountManagement::class);
    }

    private function assertDenied(callable $step, string $message): void
    {
        try {
            $step();
            $this->fail('Erwartet: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, implode(' ', $e->validator->errors()->all()));
        }
    }

    private function token(): string
    {
        $mail = Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset')->last();
        $this->assertNotNull($mail);

        return Str::afterLast((string) $mail->url, '/');
    }

    /** @return list<array<string, mixed>> Angaben je Eintrag, nach Schlüssel geordnet */
    private static function details(string $action): array
    {
        return array_values(DB::table(SecurityLog::table())->where('action', $action)->orderBy('id')->pluck('details')->map(function (mixed $details): array {
            $details = (array) json_decode((string) $details, true);
            ksort($details);

            return $details;
        })->all());
    }

    private static function logged(string $action): int
    {
        return DB::table(SecurityLog::table())->where('action', $action)->count();
    }

    public function test_liste_nur_der_eigenen_organisation_mit_recht_und_fester_feldliste(): void
    {
        $viewer = $this->user(1, 'viewer');
        $this->user(2, 'reader');
        $this->user(3, 'reader', self::ORG_B);
        AmAccounts::$leak = true;   // das Modul liefert zu viel
        $this->assertSame([$viewer->id, sprintf('0193a1b2-0000-7000-8000-%012d', 2)], array_column($this->service()->accounts($this->as($viewer, fresh: false)), 'id'));
        $this->assertDenied(fn () => $this->service()->accounts($this->as($this->user(4, 'reader'))), 'fehlt das Recht');
        $this->assertDenied(fn () => $this->service()->accounts($this->as($this->user(5, 'admin', values: ['lock_reason' => 'left']))), 'fehlt das Recht');
        $this->assertSame(['id', 'organizationId', 'name', 'email', 'roles', 'locked', 'lockReason', 'secondFactor', 'privileged', 'emergency', 'unlockable'],
            array_map(fn (\ReflectionProperty $p): string => $p->getName(), (new \ReflectionClass(ManagedAccount::class))->getProperties()), 'neue Felder nur mit Konzept');
    }

    public function test_sperren_und_entsperren(): void
    {
        $admin = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        $this->assertDenied(fn () => $this->service()->lock($this->as($admin, fresh: false), $person->id, 'left'), 'zweiten Faktor bestätigen');
        $this->assertDenied(fn () => $this->service()->lock($this->as($admin), $person->id, 'mag ich nicht'), 'Grund');
        $this->service()->lock($this->as($admin), $person->id, 'left');
        $this->assertSame(['left', 0], [$person->refresh()->lock_reason, $person->sessions]);
        $row = DB::table(SecurityLog::table())->where('action', 'accounts.locked')->first();
        $this->assertSame([$person->id, $admin->id, self::ORG_A, '{"cause":"left"}'], [$row?->target_id, $row->actor_id, $row->organization_id, json_encode(json_decode((string) $row->details, true))]);
        $this->assertSame([null, null, null], array_column($this->service()->accounts($this->as($this->user(3, 'viewer'))), 'lockReason'));
        $this->assertContains('left', array_column($this->service()->accounts($this->as($admin)), 'lockReason'));
        $person->forceFill(['lock_reason' => 'Freitext über eine Person'])->save();
        $this->assertContains('other', array_column($this->service()->accounts($this->as($admin)), 'lockReason'));
        $this->assertDenied(fn () => $this->service()->lock($this->as($admin), $person->id, 'left'), 'schon gesperrt');
        $this->service()->unlock($this->as($admin), $person->id);
        $this->assertNull($person->refresh()->lock_reason);
        $this->assertSame(1, self::logged('accounts.unlocked'));
        $this->assertDenied(fn () => $this->service()->unlock($this->as($admin), $person->id), 'nicht gesperrt');
        $person->forceFill(['lock_reason' => 'role_ended', 'unlockable' => false])->save();
        $this->assertDenied(fn () => $this->service()->unlock($this->as($admin), $person->id), 'an den Betrieb');
    }

    public function test_grenzen_beim_sperren(): void
    {
        $admin = $this->user(1, 'admin');
        $helpdesk = $this->user(2, 'helpdesk');
        $service = $this->service();
        $service->lock($this->as($helpdesk), $this->user(6, 'admin')->id, 'left');   // gleicher Rang genügt (ZF9)
        $this->assertDenied(fn () => $service->lock($this->as($admin), strtoupper($admin->id), 'left'), 'eigene Konto');
        $this->assertDenied(fn () => $service->lock($this->as($admin), $this->user(3, 'reader', self::ORG_B)->id, 'left'), 'gibt es nicht');
        $this->assertDenied(fn () => $service->lock($this->as($admin), $this->user(4, 'reader', values: ['emergency' => true])->id, 'left'), 'an den Betrieb');
        $second = $this->user(5, 'admin');
        $service->lock($this->as($admin), $second->id, 'suspected_misuse');
        $this->assertSame(2, self::logged('accounts.locked'));
    }

    public function test_letztes_verwaltungskonto_bleibt(): void
    {
        $admin = $this->user(1, 'admin');
        $other = $this->user(2, 'admin');
        $this->service()->lock($this->as($admin), $other->id, 'left');
        // Eine Person mit gleichen Rechten, aber nicht als Verwaltungskonto gezählt
        $deputy = $this->user(3, 'admin', values: ['unlockable' => false]);
        $this->assertDenied(fn () => $this->service()->lock($this->as($deputy), $admin->id, 'left'), 'an den Betrieb');
        $this->assertNull($admin->refresh()->lock_reason);
    }

    public function test_zuruecksetzen_mit_link_und_passwort(): void
    {
        $admin = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        DB::table(Passkeys::TABLE)->insert(['id' => (string) Str::uuid7(), 'account_id' => $person->id, 'user_handle' => str_repeat('h', 20), 'credential_id' => Str::random(20),
            'public_key' => 'x', 'backup_eligible' => true, 'label' => 'Telefon', 'created_on' => '2026-12-01']);
        $this->assertTrue(AccountManagement::mayChangeCredentials($admin, $person->id));
        $this->assertSame(['status' => 'issued', 'code' => null], $this->service()->resetFactor($this->as($admin), $person->id));

        $this->assertSame([null, 0], [$person->refresh()->totp, $person->sessions]);
        $this->assertSame(0, DB::table(Passkeys::TABLE)->count());
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset' && $m->hasTo('person2@schule.example'));
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'notice' && $m->hasTo('kontrolle@schule.example') && $m->url === null
            && ! str_contains($m->render(), 'person2') && str_contains($m->render(), (string) FactorReset::query()->value('id')));
        $this->assertFalse(AccountManagement::mayChangeCredentials($admin, strtoupper($person->id)));   // ZF6
        $this->assertTrue(AccountManagement::mayChangeCredentials($this->user(3, 'admin'), $person->id));

        $this->assertTrue(AccountManagement::mustUseLink(strtoupper($person->id)));
        $token = $this->token();
        $this->assertSame(['needs' => 'password'], $this->service()->inspect($token));
        $this->assertNull($this->service()->inspect('falsch'));
        $setup = fn (string $id) => AmUser::query()->whereKey($id)->update(['totp' => 'neu']);
        $this->assertDenied(fn () => $this->service()->completeReset($token, 'falsch', $setup), 'ungültig');
        $this->assertSame(1, FactorReset::query()->value('attempts'));
        try {
            $this->service()->completeReset($token, 'geheim', fn () => throw new RuntimeException('Code falsch'));
            $this->fail('Ausnahme erwartet');
        } catch (RuntimeException) {
        }
        $this->service()->completeReset($token, 'geheim', $setup);
        $this->assertSame('neu', $person->refresh()->totp);
        $this->assertFalse(AccountManagement::mustUseLink($person->id));
        $this->assertDenied(fn () => $this->service()->completeReset($token, 'geheim', $setup), 'ungültig');
        $row = FactorReset::query()->sole();
        $this->assertSame(['used', null, null], [$row->status, $row->token_hash, $row->code_hash]);
        $this->assertSame([1, 1, 1], [self::logged('accounts.factor_reset'), self::logged('accounts.factor_restore_failed'), self::logged('accounts.factor_restored')]);
        $this->assertSame([['case' => $row->id, 'code' => false, 'second_person' => false]], self::details('accounts.factor_reset'));
        $this->assertSame([['attempts' => 1, 'case' => $row->id]], self::details('accounts.factor_restore_failed'));
        $this->assertSame([['case' => $row->id]], self::details('accounts.factor_restored'));
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset' && ! $m->code);
        $this->travel(25)->hours();
        $this->assertTrue(AccountManagement::mayChangeCredentials($admin, $person->id));
        $all = (string) json_encode(DB::table(SecurityLog::table())->get());
        foreach (['schule.example', $token, hash('sha256', $token), 'geheim'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_link_verfaellt_nach_fuenf_versuchen_und_nach_sechzig_minuten(): void
    {
        $admin = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        $this->service()->resetFactor($this->as($admin), $person->id);
        for ($i = 0; $i < 5; $i++) {
            $this->assertDenied(fn () => $this->service()->completeReset($this->token(), 'falsch', fn () => null), 'ungültig');
        }
        $this->assertDenied(fn () => $this->service()->completeReset($this->token(), 'geheim', fn () => null), 'ungültig');

        $this->service()->resetFactor($this->as($admin), $person->id);
        $first = $this->token();
        $this->service()->resetFactor($this->as($admin), $person->id);
        $this->assertNull($this->service()->inspect($first), 'ein neuer Vorgang macht den alten Link ungültig');
        $this->travel(61)->minutes();
        $this->assertNull($this->service()->inspect($this->token()));
        $this->assertSame(1, AccountManagement::expireOverdue());
        $this->assertSame(0, FactorReset::query()->whereNotNull('token_hash')->count());
        $this->assertSame(3, self::logged('accounts.factor_reset_expired'));
        $this->travel(31)->days();
        $this->assertSame(2, AccountManagement::prune(), 'der letzte bleibt, bis die Person neu eingerichtet hat');
        $this->assertTrue(AccountManagement::mustUseLink($person->id));
        $this->service()->resetFactor($this->as($admin), $person->id);
        $this->service()->completeReset($this->token(), 'geheim', function (string $id): void {
            $this->assertFalse(AccountManagement::mustUseLink($id));
        });
        $this->travel(31)->days();
        $this->assertSame(2, AccountManagement::prune());
        $this->assertFalse(AccountManagement::mustUseLink($person->id));
    }

    /** PP6: Ein kürzlich per Mail zurückgesetztes Passwort zählt nicht; dann hilft nur der Code. */
    public function test_postfach_ist_nie_der_einzige_faktor(): void
    {
        $admin = $this->user(1, 'admin');
        $person = $this->user(2, 'reader', values: ['password_link_at' => now()->subDays(6)]);
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($admin), $person->id), 'übergebenen Code');
        $this->assertSame('alt', $person->refresh()->totp);
        $person->forceFill(['password_link_at' => null])->save();
        $this->service()->resetFactor($this->as($admin), $person->id);
        $person->forceFill(['password_link_at' => now()])->save();   // erst danach per Mail zurückgesetzt
        $this->assertDenied(fn () => $this->service()->completeReset($this->token(), 'geheim', fn () => null), 'ungültig');

        $code = $this->service()->resetFactor($this->as($admin), $person->id, withCode: true)['code'];
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{5}-[A-Z0-9]{5}$/', (string) $code);
        $this->assertSame(['needs' => 'code'], $this->service()->inspect($this->token()));
        Mail::assertNotQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => str_contains($m->render(), (string) $code));
        $this->assertDenied(fn () => $this->service()->completeReset($this->token(), 'geheim', fn () => null), 'ungültig');
        $this->service()->completeReset($this->token(), strtolower((string) $code), fn () => null);

        $person->forceFill(['address_changed_at' => now()->subDays(6)])->save();
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($admin), $person->id), 'Adresse');
        $person->forceFill(['address_changed_at' => now()->subDays(8)])->save();
        $this->service()->resetFactor($this->as($admin), $person->id, withCode: true);
    }

    /** PP6, PP-O5: privilegierte Konten nur zu zweit. */
    public function test_privilegiertes_konto_braucht_zweite_person(): void
    {
        $first = $this->user(1, 'admin');
        $second = $this->user(2, 'admin');
        $person = $this->user(3, 'head');
        $this->assertSame(['status' => 'pending', 'code' => null], $this->service()->resetFactor($this->as($first), $person->id, withCode: true, check: RequestCheck::InPerson));
        $this->assertSame('alt', $person->refresh()->totp);
        Mail::assertNothingQueued();
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($second), $person->id, check: RequestCheck::InPerson), 'wartet schon');
        $id = $this->service()->pendingResets($this->as($second, fresh: false))->sole()->id;
        $this->assertCount(0, $this->service()->pendingResets($this->as($this->user(4, 'admin', self::ORG_B))));

        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($first), $id), 'zweite Person');
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($person), $id), 'fehlt das Recht');
        $this->assertDenied(fn () => $this->service()->rejectReset($this->as($person), $id), 'fehlt das Recht');
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($second, fresh: false), $id), 'zweiten Faktor bestätigen');
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($this->user(5, 'admin', self::ORG_B)), $id), 'erledigt oder verfallen');
        $code = $this->service()->confirmReset($this->as($second), $id)['code'];   // immer mit Code (ZF10)
        $this->assertSame(['needs' => 'code'], $this->service()->inspect($this->token()));
        $this->assertNotSame('', $code);
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset' && $m->code && $m->hasTo('person3@schule.example'));
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'notice');
        $this->assertSame([['case' => $id, 'check' => 'in_person']], self::details('accounts.factor_reset_requested'));
        $this->assertSame([['case' => $id, 'code' => true, 'second_person' => true]], self::details('accounts.factor_reset'));
        $this->assertNull($person->refresh()->totp);
        $this->assertFalse(AccountManagement::mayChangeCredentials($first, $person->id));
        $this->assertFalse(AccountManagement::mayChangeCredentials($second, $person->id));
        $this->travel(6)->days();
        $this->assertFalse(AccountManagement::mayChangeCredentials($second, $person->id), 'ZF10: 7 Tage für beide');
        $this->travel(2)->days();
        $this->assertTrue(AccountManagement::mayChangeCredentials($first, $person->id));
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($second), $id), 'erledigt oder verfallen');
    }

    /** Rolle weg, allein zurücksetzen, Rolle zurück: Der Link gilt dann nicht. */
    public function test_rolle_erst_nach_dem_zuruecksetzen(): void
    {
        $person = $this->user(2, 'reader');
        $this->service()->resetFactor($this->as($this->user(1, 'admin')), $person->id);
        $person->refresh()->forceFill(['privileged' => true])->save();
        $this->assertDenied(fn () => $this->service()->completeReset($this->token(), 'geheim', fn () => $this->fail('nicht einrichten')), 'ungültig');
        $this->assertSame('expired', FactorReset::query()->sole()->status);
        $this->assertTrue(AccountManagement::mustUseLink($person->id));
        $this->assertSame([['case' => FactorReset::query()->sole()->id, 'cause' => 'second_person']], self::details('accounts.factor_restore_failed'));
    }

    public function test_erste_person_gesperrt_oder_ohne_recht(): void
    {
        $first = $this->user(1, 'admin');
        $second = $this->user(2, 'admin');
        $person = $this->user(3, 'head');
        $this->service()->resetFactor($this->as($first), $person->id, check: RequestCheck::InPerson);
        $first->forceFill(['role' => 'reader'])->save();
        $id = FactorReset::query()->sole()->id;
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($second), $id), 'erste Person');
        $first->forceFill(['role' => 'admin'])->save();
        $this->service()->resetFactor($this->as($first), $this->user(4, 'reader')->id, withCode: true);
        $this->service()->lock($this->as($second), $first->id, 'suspected_misuse');
        $this->assertSame(['expired'], FactorReset::query()->distinct()->pluck('status')->all());
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($second), $id), 'erledigt oder verfallen');
    }

    public function test_ohne_protokoll_kein_zuruecksetzen(): void
    {
        $admin = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        $odd = $this->user(3, 'admin');
        AmUser::query()->whereKey($odd->id)->update(['id' => 'konto-3']);
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as(AmUser::query()->findOrFail('konto-3')), $person->id), 'protokollieren');
        Schema::drop(SecurityLog::table());
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($admin), $person->id), 'protokollieren');
        $this->service()->lock($this->as($admin), $person->id, 'left');   // sperren geht immer
        $this->assertDenied(fn () => $this->service()->unlock($this->as($admin), $person->id), 'protokollieren');
    }

    /** Beim Bestätigen gelten dieselben Voraussetzungen wie beim Beantragen; sonst bleibt der Faktor. */
    public function test_bestaetigen_nur_mit_protokoll_und_kontrolle(): void
    {
        $first = $this->user(1, 'admin');
        $person = $this->user(3, 'head');
        $this->user(4, 'admin');
        AmUser::query()->whereKey($this->user(2, 'admin')->id)->update(['id' => 'konto-2']);
        $odd = AmUser::query()->findOrFail('konto-2');
        $this->service()->resetFactor($this->as($first), $person->id, check: RequestCheck::InPerson);
        $id = FactorReset::query()->sole()->id;
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($odd), $id), 'protokollieren');
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($first), 'keine-kennung'), 'erledigt oder verfallen');
        config(['eduksx.account_management.contact' => 'keine Adresse']);
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($this->user(5, 'admin')), $id), 'Funktionsadresse');
        $this->assertDenied(fn () => $this->service()->resetOnServer($person->id, self::ORG_A, 'SR-2026-20'), 'Funktionsadresse');
        $this->assertSame(['alt', 'pending'], [$person->refresh()->totp, FactorReset::query()->sole()->status]);

        $person->forceFill(['lock_reason' => 'left', 'unlockable' => true])->save();
        $this->assertDenied(fn () => $this->service()->unlock($this->as($odd), $person->id), 'protokollieren');
    }

    public function test_antrag_ablehnen_und_verfallen(): void
    {
        $first = $this->user(1, 'admin');
        $second = $this->user(2, 'admin');
        $person = $this->user(3, 'head');
        $this->service()->resetFactor($this->as($first), $person->id, check: RequestCheck::InPerson);
        $this->service()->rejectReset($this->as($second), FactorReset::query()->sole()->id);
        $this->assertSame(1, self::logged('accounts.factor_reset_rejected'));
        $this->service()->resetFactor($this->as($first), $person->id, check: RequestCheck::InPerson);
        $id = (string) FactorReset::query()->where('status', 'pending')->value('id');
        $this->travel(8)->days();
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($second), $id), 'erledigt oder verfallen');
        $this->service()->resetFactor($this->as($first), $person->id, check: RequestCheck::InPerson);   // der verfallene Antrag steht nicht im Weg
        $this->assertSame('alt', $person->refresh()->totp);
    }

    public function test_grenzen_beim_zuruecksetzen(): void
    {
        $admin = $this->user(1, 'admin');
        $service = $this->service();
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin), $this->user(2, 'admin')->id), 'an den Betrieb');   // ZF2
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin), $admin->id), 'eigene Konto');
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin), $this->user(3, 'reader', values: ['emergency' => true])->id), 'an den Betrieb');
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin), $this->user(4, 'reader', values: ['lock_reason' => 'left'])->id), 'gesperrt');
        $person = $this->user(5, 'reader');
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin, fresh: false), $person->id), 'zweiten Faktor bestätigen');
        config(['eduksx.account_management.contact' => null]);
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin), $person->id), 'Funktionsadresse');
        config(['eduksx.account_management.contact' => 'kontrolle@schule.example']);
        for ($i = 0; $i < 5; $i++) {
            $service->resetFactor($this->as($admin), $person->id);
        }
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin), $person->id), 'Zu viele');   // ZF7
        $this->assertSame(1, self::logged('accounts.factor_reset_limited'));
        $lock = Cache::lock('eduksx.accounts.factor-reset.'.hash('sha256', $admin->id), 30);
        $this->assertTrue($lock->get());
        $this->assertDenied(fn () => $service->resetFactor($this->as($admin), $person->id), 'läuft noch');
        $lock->release();
        $this->travel(25)->hours();
        $service->resetFactor($this->as($admin), $person->id);
    }

    /** Ist das Konto beim Einrichten gesperrt, gilt der Link nicht. */
    public function test_gesperrtes_konto_richtet_nichts_ein(): void
    {
        $person = $this->user(2, 'reader');
        $this->service()->resetFactor($this->as($this->user(1, 'admin')), $person->id);
        $person->refresh()->forceFill(['lock_reason' => 'left'])->save();
        $this->assertDenied(fn () => $this->service()->completeReset($this->token(), 'geheim', fn () => null), 'ungültig');
    }

    /** Kennt die Brücke zum Anmeldedienst das Konto nicht, gilt es nicht als lokal. */
    public function test_konto_des_anmeldedienstes(): void
    {
        $accounts = $this->createStub(AccountResolver::class);
        $accounts->method('find')->willReturn(null);
        Federation::accountsUsing($accounts);
        try {
            $this->assertDenied(fn () => $this->service()->resetFactor($this->as($this->user(1, 'admin')), $this->user(2, 'reader')->id), 'Anmeldedienst');
            $local = $this->createStub(AccountResolver::class);
            $local->method('find')->willReturnCallback(fn (string $id): ?AmUser => AmUser::query()->find($id));
            Federation::accountsUsing($local);
            $this->assertSame('issued', $this->service()->resetFactor($this->as($this->user(3, 'admin')), $this->user(4, 'reader')->id)['status']);
        } finally {
            Federation::accountsUsing(null);
        }
    }

    public function test_versandfehler_steht_im_protokoll(): void
    {
        $admin = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        Log::spy();
        Mail::shouldReceive('to')->twice()->andThrow(new RuntimeException('person2@schule.example abgelehnt'));
        $this->assertSame('issued', $this->service()->resetFactor($this->as($admin), $person->id)['status']);
        $this->assertSame(2, self::logged('accounts.factor_reset_mail_failed'));
        (new AccountManagementMail('notice', case: FactorReset::query()->sole()->id))->failed(new RuntimeException('später abgewiesen'));   // aus der Warteschlange
        $this->assertSame(3, self::logged('accounts.factor_reset_mail_failed'));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'schule.example'))->twice();
    }

    public function test_konto_geloescht(): void
    {
        $first = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        $boss = $this->user(3, 'head');
        $this->user(4, 'admin');
        $this->service()->resetFactor($this->as($first), $person->id, check: RequestCheck::InPerson);
        $this->service()->resetFactor($this->as($first), $boss->id, check: RequestCheck::InPerson);
        $this->assertSame(2, AccountManagement::forgetAccount(strtoupper($first->id)));
        $this->assertSame(0, FactorReset::query()->whereNotNull('requested_by_id')->count());
        $this->assertSame('expired', FactorReset::query()->where('account_id', $boss->id)->value('status'));
        AccountManagement::forgetAccount($person->id);
        $this->assertSame(0, FactorReset::query()->where('account_id', $person->id)->count());
        $this->assertSame(0, AccountManagement::forgetAccount(''));
        $this->assertSame(SecurityRetention::days('security'), SecurityRetention::days(SecurityRetention::category('accounts.factor_reset')));
    }

    /** Der verfallene Vorgang überlebt den späteren erledigten nie, auch wenn die handelnde Person dazwischen gelöscht wird. */
    public function test_aufraeumen_sperrt_niemanden_aus(): void
    {
        $first = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        $this->service()->resetFactor($this->as($first), $person->id, check: RequestCheck::InPerson);
        $this->travel(2)->hours();
        AccountManagement::expireOverdue();
        $this->service()->resetFactor($this->as($this->user(3, 'admin')), $person->id, check: RequestCheck::InPerson);
        $this->service()->completeReset($this->token(), 'geheim', fn () => null);
        $this->travel(20)->days();
        AccountManagement::forgetAccount($first->id);
        FactorReset::query()->where('status', 'expired')->touch();   // selbst wenn die Frist des älteren neu begänne
        $this->travel(11)->days();
        AccountManagement::prune();
        $this->assertFalse(AccountManagement::mustUseLink($person->id));
        $this->travel(31)->days();
        AccountManagement::prune();
        $this->assertSame(0, FactorReset::query()->count());
    }

    public function test_geloeschte_zweite_person_beendet_den_vorgang(): void
    {
        $second = $this->user(2, 'admin');
        $person = $this->user(3, 'head');
        $this->service()->resetFactor($this->as($this->user(1, 'admin')), $person->id, check: RequestCheck::InPerson);
        $this->service()->confirmReset($this->as($second), FactorReset::query()->sole()->id);
        AccountManagement::forgetAccount($second->id);
        $this->assertSame(['expired', null], [FactorReset::query()->sole()->status, FactorReset::query()->sole()->confirmed_by_id]);
        $this->assertSame(1, self::logged('accounts.factor_reset_expired'));
    }

    /** ZF2, ZF10: Wen niemand übertrifft, setzt nur der Server zurück, auf Antrag einer und mit Bestätigung einer zweiten Person des Betriebs (#555). */
    public function test_auf_dem_server_zuruecksetzen(): void
    {
        $admin = $this->user(1, 'admin', values: ['privileged' => true]);
        $run = fn (array $options): PendingCommand => $this->pendingCommand(['konto' => $admin->id, '--organisation' => self::ORG_A, '--no-interaction' => true, ...$options]);
        $run([])->expectsOutputToContain('--auftrag')->assertFailed()->run();
        $request = ['--auftrag' => 'SR-2026-14', '--kuerzel' => 'ab'];
        $confirm = ['--auftrag' => 'SR-2026-14', '--kuerzel' => 'cd', '--bestaetigen' => true];
        $run([...$request, '--organisation' => self::ORG_B])->assertSuccessful()->run();
        $run([...$confirm, '--organisation' => self::ORG_B])->expectsOutputToContain('nicht')->assertFailed()->run();
        $run($confirm)->expectsOutputToContain('keinen offenen Antrag')->assertFailed()->run();
        $run($request)->expectsOutputToContain('Beantragt')->assertSuccessful()->run();
        $this->assertSame('alt', $admin->refresh()->totp);
        $this->pendingCommand(['konto' => $admin->id, '--organisation' => self::ORG_A, ...$confirm])
            ->expectsConfirmation('Alle Faktoren dieses Kontos löschen und seine Sitzungen beenden?', 'no')->assertFailed()->run();
        $this->assertSame('alt', $admin->refresh()->totp);
        $run($confirm)->expectsOutputToContain('Code, nur jetzt sichtbar')->assertSuccessful()->run();
        $this->assertNull($admin->refresh()->totp);
        $row = DB::table(SecurityLog::table())->where('action', 'accounts.factor_reset')->first();
        $this->assertSame(['console', 'SR-2026-14', null], [$row?->actor_type, $row->reason, $row->actor_id]);

        $code = $this->service()->resetOnServer($admin->id, self::ORG_A, 'SR-2026-15');
        $this->assertSame([self::ORG_A], FactorReset::query()->pluck('organization_id')->unique()->values()->all());
        $this->assertSame(1, FactorReset::query()->where('status', 'issued')->count(), 'der frühere Link gilt nicht mehr');
        $mails = Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset');
        $this->assertSame([true, true], $mails->map(fn (AccountManagementMail $m): bool => $m->code)->values()->all());
        $this->assertSame(['needs' => 'code'], $this->service()->inspect($this->token()));
        $this->service()->completeReset($this->token(), $code, fn () => null);
        $this->assertFalse(AccountManagement::mustUseLink($admin->id));
        $this->assertDenied(fn () => $this->service()->resetOnServer($this->user(4, 'reader', values: ['emergency' => true])->id, self::ORG_A, 'SR-2026-16'), 'notfallkonto');
        $this->assertDenied(fn () => $this->service()->resetOnServer($this->user(5, 'reader', values: ['lock_reason' => 'left'])->id, self::ORG_A, 'SR-2026-17'), 'gesperrt');
    }

    /** Ein wartender Antrag endet, wenn der Server zurücksetzt; die zweite Person kann danach nichts mehr bestätigen. */
    public function test_server_beendet_wartenden_antrag(): void
    {
        $person = $this->user(3, 'head');
        $this->user(2, 'admin');
        $this->service()->resetFactor($this->as($this->user(1, 'admin')), $person->id, check: RequestCheck::InPerson);
        $id = FactorReset::query()->sole()->id;
        $this->service()->resetOnServer($person->id, self::ORG_A, 'SR-2026-18');
        $this->assertSame('expired', FactorReset::query()->findOrFail($id)->status);
        $this->assertSame([['case' => $id]], self::details('accounts.factor_reset_expired'));
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as(AmUser::query()->where('role', 'admin')->orderByDesc('id')->firstOrFail()), $id), 'erledigt oder verfallen');
    }

    /** #554: Die Kontoverwaltung hat keine Fachrechte und sperrt trotzdem das Konto einer Schulleitung (ZF8, ZF9). */
    public function test_kontoverwaltung_ohne_fachrechte_sperrt_schulleitung(): void
    {
        $helpdesk = $this->user(1, 'helpdesk');
        $head = $this->user(2, 'head');
        $reader = $this->user(3, 'reader');
        $this->service()->lock($this->as($helpdesk), $head->id, 'suspected_misuse');
        $this->assertSame('suspected_misuse', $head->refresh()->lock_reason);
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'locked' && $m->hasTo('person2@schule.example') && str_contains($m->render(), 'gesperrt') && ! str_contains($m->render(), 'Missbrauch'));
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'locked_notice' && $m->hasTo('kontrolle@schule.example') && ! str_contains($m->render(), 'person2') && ! str_contains($m->render(), $head->id));
        $this->service()->lock($this->as($helpdesk), $reader->id, 'left');
        Mail::assertQueued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'locked' && $m->hasTo('person3@schule.example'));
        Mail::assertQueuedCount(3);   // für Rang 1 nichts an die Funktionsadresse
        foreach (['unlocked', 'unlocked_notice'] as $kind) {
            $this->assertStringContainsString($kind === 'unlocked' ? 'wieder anmelden' : 'entsperrt', (new AccountManagementMail($kind))->render());
        }
    }

    /** ZF9: Nach einem Verdacht entsperrt ein geschütztes Konto nur eine andere Person als jene, die gesperrt hat. */
    public function test_entsperren_nach_verdacht_nur_durch_zweite_person(): void
    {
        $first = $this->user(1, 'helpdesk');
        $second = $this->user(2, 'admin');
        $head = $this->user(3, 'head');
        $this->service()->lock($this->as($first), $head->id, 'suspected_misuse');
        $this->assertDenied(fn () => $this->service()->unlock($this->as($first), $head->id), 'an den Betrieb');
        config(['eduksx.account_management.contact' => null]);
        $this->assertDenied(fn () => $this->service()->unlock($this->as($second), $head->id), 'an den Betrieb');   // sonst verriete die Antwort den Rang
        config(['eduksx.account_management.contact' => 'kontrolle@schule.example']);
        $this->service()->unlock($this->as($second), $head->id, check: RequestCheck::InPerson);
        $this->assertNull($head->refresh()->lock_reason);

        $head->forceFill(['lock_reason' => 'suspected_misuse'])->save();   // vom Modul gesperrt: der Eintrag im Protokoll gehört zur früheren Sperre
        $this->assertDenied(fn () => $this->service()->unlock($this->as($second), $head->id), 'an den Betrieb');
        $head->forceFill(['lock_reason' => null])->save();

        // Wer mit einem harmlosen Grund zuvorkommt, hebt den Verdacht einer anderen Person nicht auf
        $this->service()->lock($this->as($first), $head->id, 'left');
        $this->assertDenied(fn () => $this->service()->lock($this->as($second), $head->id, 'unused'), 'schon gesperrt');
        $this->service()->lock($this->as($second), $head->id, 'suspected_misuse');
        $this->assertSame('suspected_misuse', $head->refresh()->lock_reason);
        $this->assertDenied(fn () => $this->service()->lock($this->as($second), $head->id, 'left'), 'schon gesperrt');
        $this->assertDenied(fn () => $this->service()->unlock($this->as($second), $head->id), 'an den Betrieb');
        $this->service()->unlock($this->as($first), $head->id, check: RequestCheck::InPerson);

        $this->service()->lock($this->as($first), $head->id, 'left');
        $this->service()->unlock($this->as($first), $head->id, check: RequestCheck::InPerson);   // kein Vorfall: eine Person genügt
        $head->forceFill(['lock_reason' => 'vom_modul'])->save();
        DB::table(SecurityLog::table())->where('action', 'accounts.locked')->delete();
        $this->assertDenied(fn () => $this->service()->unlock($this->as($second), $head->id), 'an den Betrieb');   // wer gesperrt hat, ist nicht bekannt
        $reader = $this->user(4, 'reader');
        $this->service()->lock($this->as($first), $reader->id, 'suspected_misuse');
        $this->service()->unlock($this->as($first), $reader->id);   // Rang 1
        $this->assertNull($reader->refresh()->lock_reason);
    }

    /** ZF8: Eine Abweisung sagt immer dasselbe, ob Plattform, Notfallkonto, mehrere Organisationen oder letztes Verwaltungskonto. */
    public function test_abweisung_nennt_keinen_grund(): void
    {
        $admin = $this->user(1, 'admin');
        $this->createAssignments();
        $several = $this->user(2, 'reader');
        $this->assign($several, self::ORG_B);
        $platform = $this->user(3, 'reader');
        DB::table('access_platform_assignments')->insert(['id' => (string) Str::uuid7(), 'actor' => 'person', 'subject' => $platform->id, 'role' => 'platform_operator', 'valid_from' => '2026-12-01 00:00:00',
            'valid_until' => '2027-12-01 00:00:00', 'state' => 'requested', 'requested_by_id' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $messages = [];
        foreach ([$several, $platform, $this->user(4, 'reader', values: ['emergency' => true])] as $account) {
            foreach ([fn () => $this->service()->lock($this->as($admin), $account->id, 'left'), fn () => $this->service()->resetFactor($this->as($admin), $account->id, withCode: true)] as $step) {
                try {
                    $step();
                    $this->fail('Abweisung erwartet');
                } catch (ValidationException $e) {
                    $messages[] = $e->getMessage();
                }
            }
        }
        $this->assertCount(6, $messages);
        $this->assertSame(['Dieser Schritt ist für dieses Konto hier nicht möglich. Bitte wenden Sie sich an den Betrieb.'], array_values(array_unique($messages)));
        $this->assertSame(6, self::logged('accounts.refused'));
        $this->assertSame([[], [], [], [], [], []], self::details('accounts.refused'));
        // Rechte nur in der eigenen Organisation: möglich
        $own = $this->user(5, 'reader');
        $this->assign($own, self::ORG_A);
        $this->service()->lock($this->as($admin), $own->id, 'left');
        $this->assertSame('left', $own->refresh()->lock_reason);
    }

    /** ZF10: Hat die Schule nur eine Person der Kontoverwaltung, setzt nur der Server ein geschütztes Konto zurück. */
    public function test_ohne_zweite_person_nur_auf_dem_server(): void
    {
        $admin = $this->user(1, 'admin');
        $head = $this->user(2, 'head');
        $this->user(3, 'admin', values: ['lock_reason' => 'left']);
        $this->user(4, 'viewer');
        $this->user(5, 'admin', self::ORG_B);
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($admin), $head->id), 'an den Betrieb');
        $this->assertSame(0, FactorReset::query()->count());
        $this->user(6, 'helpdesk');
        $this->assertSame('pending', $this->service()->resetFactor($this->as($admin), $head->id, check: RequestCheck::InPerson)['status']);
    }

    /** ZF8: Der Rang gilt beim Ausführen nochmals; inzwischen Verwaltung heisst nur noch auf dem Server. */
    public function test_rang_steigt_vor_dem_bestaetigen(): void
    {
        $first = $this->user(1, 'admin');
        $second = $this->user(2, 'admin');
        $head = $this->user(3, 'head');
        $this->service()->resetFactor($this->as($first), $head->id, check: RequestCheck::InPerson);
        $id = FactorReset::query()->sole()->id;
        $head->forceFill(['role' => 'viewer'])->save();
        $this->assertDenied(fn () => $this->service()->confirmReset($this->as($second), $id), 'an den Betrieb');
        $head->forceFill(['role' => 'head'])->save();
        $code = $this->service()->confirmReset($this->as($second), $id)['code'];
        $this->createAssignments();
        $this->assign($head, self::ORG_A, 'org_admin');
        $this->assertDenied(fn () => $this->service()->completeReset($this->token(), $code, fn () => $this->fail('nicht einrichten')), 'ungültig');
    }

    /** Ein Modul, das noch «alle Rechte» vergleicht, meldet ein Konto der Verwaltung als tiefer: Zurücksetzen geht trotzdem nur auf dem Server. */
    public function test_modul_mit_altem_vergleich(): void
    {
        AmAccounts::$old = true;
        $admin = $this->user(1, 'admin');
        $this->user(2, 'admin');
        $helpdesk = $this->user(3, 'helpdesk', values: ['privileged' => true]);
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($admin), $helpdesk->id), 'an den Betrieb');
        $this->service()->lock($this->as($admin), $helpdesk->id, 'left');
        $this->assertSame('left', $helpdesk->refresh()->lock_reason);
    }

    /** ZF9: Eine Meldung, die nicht hinausgeht, steht im Protokoll; die Sperre bleibt. */
    public function test_ausgefallene_meldung_beim_sperren(): void
    {
        $admin = $this->user(1, 'admin');
        $head = $this->user(2, 'head');
        config(['eduksx.account_management.contact' => null]);
        $this->service()->lock($this->as($admin), $head->id, 'left');
        $this->assertSame([['kind' => 'locked_notice']], self::details('accounts.notice_failed'));
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('person3@schule.example abgelehnt'));
        $this->service()->lock($this->as($admin), $this->user(3, 'reader')->id, 'left');
        $this->assertSame([['kind' => 'locked_notice'], ['kind' => 'locked']], self::details('accounts.notice_failed'));
        (new AccountManagementMail('unlocked', account: $head->id, organization: self::ORG_A))->failed(new RuntimeException('später'));
        $this->assertSame(3, self::logged('accounts.notice_failed'));
    }

    /** ZF9: begrenzt je Person; abgewiesene Schritte zählen nicht. */
    public function test_anzahl_der_sperren_ist_begrenzt(): void
    {
        config(['eduksx.account_management.locks_per_day' => 2]);
        $admin = $this->user(1, 'admin');
        $person = $this->user(2, 'reader');
        $this->assertDenied(fn () => $this->service()->unlock($this->as($admin), $person->id), 'nicht gesperrt');
        $this->service()->lock($this->as($admin), $person->id, 'left');
        $this->service()->unlock($this->as($admin), $person->id);
        $this->assertDenied(fn () => $this->service()->lock($this->as($admin), $person->id, 'left'), 'Zu viele');
        $this->assertSame([['limit' => 2]], self::details('accounts.lock_limited'));
        $this->service()->lock($this->as($this->user(3, 'admin')), $person->id, 'left');
        $this->travel(25)->hours();
        $this->service()->unlock($this->as($admin), $person->id);
    }

    /** ZF9: Auf dem Server sperrt eine Person jedes Konto, entsperrt wird nur zu zweit und nie eine fremde Sperre. */
    public function test_auf_dem_server_sperren_und_entsperren(): void
    {
        $admin = $this->user(1, 'admin');
        $base = ['konto' => $admin->id, '--organisation' => self::ORG_A, '--auftrag' => 'SR-2026-30'];
        $run = function (array $options) use ($base): PendingCommand {
            $command = $this->artisan('eduksx:konto-sperre', [...$base, ...$options]);
            $this->assertInstanceOf(PendingCommand::class, $command);

            return $command;
        };
        $run(['--kuerzel' => 'ab'])->expectsOutputToContain('Entweder --grund')->assertFailed()->run();
        $run(['--kuerzel' => 'ab', '--grund' => 'x', '--aufheben' => true])->expectsOutputToContain('Entweder --grund')->assertFailed()->run();
        $run(['--kuerzel' => 'ab', '--grund' => 'freitext'])->expectsOutputToContain('suspected_misuse')->assertFailed()->run();
        $run(['--kuerzel' => 'ab', '--grund' => 'suspected_misuse'])->expectsOutputToContain('Gesperrt')->assertSuccessful()->run();   // auch das letzte Verwaltungskonto
        $this->assertSame('suspected_misuse', $admin->refresh()->lock_reason);
        $run(['--kuerzel' => 'ab', '--grund' => 'left'])->expectsOutputToContain('schon gesperrt')->assertFailed()->run();
        $this->assertDenied(fn () => $this->service()->unlock($this->as($this->user(2, 'admin')), $admin->id), 'an den Betrieb');   // wer auf dem Server sperrt, steht nicht als Konto im Protokoll

        $admin->forceFill(['unlockable' => false])->save();
        $this->twoPeople('eduksx:konto-sperre', [...$base, '--aufheben' => true])->expectsOutputToContain('eigenen Weg')->assertFailed()->run();
        $admin->forceFill(['unlockable' => true])->save();
        $run(['--kuerzel' => 'cd', '--aufheben' => true, '--bestaetigen' => true])->expectsOutputToContain('Entsperrt')->assertSuccessful()->run();   // der Antrag blieb offen
        $this->assertNull($admin->refresh()->lock_reason);
        $row = DB::table(SecurityLog::table())->where('action', 'accounts.unlocked')->first();
        $this->assertSame(['console', 'SR-2026-30'], [$row?->actor_type, $row->reason]);
        $this->twoPeople('eduksx:konto-sperre', [...$base, '--aufheben' => true])->expectsOutputToContain('nicht gesperrt')->assertFailed()->run();
        $this->assertSame(1, self::logged('accounts.locked'));
        $this->app->offsetUnset(ManagedAccounts::class);
        $run(['--kuerzel' => 'ab', '--grund' => 'left'])->expectsOutputToContain('ManagedAccounts')->assertFailed()->run();
    }

    private function createAssignments(): void
    {
        foreach (['2026_12_18_000200_create_access_assignments_table', '2026_12_18_001000_create_access_platform_assignments_table'] as $file) {
            (require __DIR__.'/../../../database/migrations/access-assignments/'.$file.'.php')->up();
        }
    }

    private function assign(AmUser $user, string $organizationId, string $role = 'pedagogy.teacher'): void
    {
        DB::table('access_assignments')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'actor' => 'person', 'subject' => $user->id, 'function_role' => $role,
            'scopes' => '{}', 'valid_from' => '2026-12-01 00:00:00', 'state' => 'active', 'requested_by_id' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $arguments */
    private function pendingCommand(array $arguments): PendingCommand
    {
        $command = $this->artisan('eduksx:zweiter-faktor', $arguments);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    /** Auch an der Anwendung vorbei: nie dieselbe Person zweimal, nie die betroffene. */
    public function test_datenbank_verlangt_verschiedene_personen(): void
    {
        $this->expectException(QueryException::class);
        // eigene Teiltransaktion: Die Ablehnung bricht unter PostgreSQL die Testtransaktion nicht ab, sonst scheitert das Aufräumen
        DB::transaction(fn () => (new FactorReset)->forceFill(['account_id' => 'konto-a', 'status' => 'pending', 'requested_by_id' => 'konto-b', 'confirmed_by_id' => 'konto-b', 'expires_at' => now()->addDay()])->save());
    }

    public function test_ohne_tabelle(): void
    {
        Schema::drop(FactorReset::TABLE);
        $admin = $this->user(1, 'admin');
        $this->assertDenied(fn () => $this->service()->resetFactor($this->as($admin), $this->user(2, 'reader')->id), 'noch nicht eingerichtet');
        $this->assertCount(0, $this->service()->pendingResets($this->as($admin)));
        $this->assertNull($this->service()->inspect('x'));
        $this->assertDenied(fn () => $this->service()->completeReset('x', 'y', fn () => null), 'ungültig');
        $this->assertTrue(AccountManagement::mayChangeCredentials($admin, 'x'));
        $this->assertSame([0, 0, 0], [AccountManagement::expireOverdue(), AccountManagement::prune(), AccountManagement::forgetAccount('x')]);
    }
}

/**
 * @property string $id
 * @property string $email
 * @property string $role
 * @property string|null $organization_id
 * @property string $password
 * @property bool $privileged
 * @property bool $emergency
 * @property bool $unlockable
 * @property string|null $lock_reason
 * @property string|null $totp
 * @property int $sessions
 */
final class AmUser extends User
{
    protected $table = 'am_users';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['privileged' => 'boolean', 'emergency' => 'boolean', 'unlockable' => 'boolean', 'password_link_at' => 'immutable_datetime', 'address_changed_at' => 'immutable_datetime'];
}

final class AmAccounts implements ManagedAccounts
{
    public static bool $leak = false;

    /** Vergleicht noch, wer mehr Rechte hat */
    public static bool $old = false;

    public function organizationId(Authenticatable $actor): ?string
    {
        return $actor instanceof AmUser ? $actor->organization_id : null;
    }

    public function isActive(Authenticatable $actor): bool
    {
        return $actor instanceof AmUser && $actor->lock_reason === null;
    }

    public function hasRight(string $accountId, string $right, ?string $organizationId): bool
    {
        $user = $this->user($accountId);

        return $this->isActive($user) && $user->organization_id === $organizationId && in_array($right, Abilities::forRoles([$user->role]), true);
    }

    public function accounts(?string $organizationId): iterable
    {
        return AmUser::query()->when(! self::$leak, fn ($q) => $q->where('organization_id', $organizationId))->orderBy('id')->get()->map(self::present(...))->all();
    }

    public function account(string $accountId, ?string $organizationId): ?ManagedAccount
    {
        $user = AmUser::query()->find(strtolower($accountId));   // die Organisation prüft auch der Core

        return $user instanceof AmUser ? self::present($user) : null;
    }

    public function compareRights(Authenticatable $actor, string $accountId): int
    {
        if (self::$old) {
            return 1;
        }

        return $actor instanceof AmUser ? self::rank($actor) <=> self::rank($this->user($accountId)) : -1;
    }

    public function isLastAdministrator(string $accountId, ?string $organizationId): bool
    {
        return $this->user($accountId)->role === 'admin'
            && ! AmUser::query()->where('role', 'admin')->where('organization_id', $organizationId)->whereNull('lock_reason')->where('unlockable', true)->whereKeyNot($accountId)->lockForUpdate()->exists();
    }

    public function lock(string $accountId, string $reason): void
    {
        $this->user($accountId)->forceFill(['lock_reason' => $reason, 'sessions' => 0])->save();
    }

    public function unlock(string $accountId): void
    {
        $this->user($accountId)->forceFill(['lock_reason' => null])->save();
    }

    public function clearSecondFactor(string $accountId): void
    {
        $this->user($accountId)->forceFill(['totp' => null, 'sessions' => 0])->save();
    }

    public function verifyPassword(string $accountId, string $password): bool
    {
        return hash_equals($this->user($accountId)->password, $password);
    }

    public function passwordResetByLinkAt(string $accountId): ?DateTimeInterface
    {
        return $this->user($accountId)->getAttribute('password_link_at');
    }

    public function addressChangedByOtherAt(string $accountId): ?DateTimeInterface
    {
        return $this->user($accountId)->getAttribute('address_changed_at');
    }

    private function user(string $id): AmUser
    {
        return AmUser::query()->findOrFail($id);
    }

    private static function rank(AmUser $user): int
    {
        return max(AccountRank::of($user->id, Abilities::forRoles([$user->role])), $user->privileged ? AccountRank::PROTECTED : AccountRank::NORMAL);
    }

    private static function present(AmUser $user): ManagedAccount
    {
        return new ManagedAccount($user->id, $user->organization_id, 'Person', $user->email, [$user->role], $user->lock_reason !== null, $user->lock_reason,
            $user->totp !== null, self::rank($user) > AccountRank::NORMAL, $user->emergency, $user->unlockable);
    }
}
