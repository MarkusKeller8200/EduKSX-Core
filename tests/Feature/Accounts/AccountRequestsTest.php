<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Accounts\AccountProvisioning;
use EduKSX\Core\Accounts\AccountRequest;
use EduKSX\Core\Accounts\AccountRequestMail;
use EduKSX\Core\Accounts\AccountRequests;
use EduKSX\Core\Accounts\NewAccount;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Spam\SpamGuard;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Registrierung mit Einladung und Freigabe (#354, KONZEPT-ANMELDUNG §3b, RG1–RG10). Nur erfundene Daten (R14). */
final class AccountRequestsTest extends TestCase
{
    use RefreshDatabase;

    private const ORG_A = '0193a1b2-0000-7000-8000-0000000000aa';

    private const ORG_B = '0193a1b2-0000-7000-8000-0000000000bb';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/account-requests');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.auth.local', true);
        $app['config']->set('eduksx.spam.provider', 'honeypot');
        $app['config']->set('eduksx.spam.min_seconds', 0);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('eduksx.account_requests.allow_sync_queue', true);
        $app['config']->set('eduksx.access', [
            'abilities' => [
                'accounts.invite' => ['scope_action' => 'admin'],
                'accounts.approve' => ['scope_action' => 'admin'],
            ],
            'roles' => [
                'reader' => [],
                'editor' => [],
                'inviter' => ['accounts.invite'],
                'approver' => ['accounts.approve'],
                'admin' => ['accounts.invite', 'accounts.approve'],
            ],
        ]);
        $app['config']->set('eduksx.role_requests.roles', ['admin']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        Schema::create('ar_users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('email');
            $t->string('role', 20);
            $t->uuid('organization_id')->nullable();
            $t->string('password')->nullable();
            $t->string('privacy_notice_version', 20)->nullable();
            $t->boolean('active')->default(true);
        });
        $this->app->bind(AccountProvisioning::class, ArProvisioning::class);
        Abilities::registerGates(fn (ArUser $u): array => [$u->role]);
        Mail::fake();
        $this->enable('invitation');
    }

    private function enable(string $mode, string $version = '2026-12'): void
    {
        app(Settings::class)->set([AccountRequests::SETTING => $mode, AccountRequests::PRIVACY_NOTICE => $version]);
        app()->forgetScopedInstances();
    }

    private function user(string $n, string $role, ?string $org = self::ORG_A, string $email = ''): ArUser
    {
        $user = new ArUser;
        $user->forceFill(['id' => sprintf('0193a1b2-0000-7000-8000-%012d', (int) $n), 'role' => $role,
            'organization_id' => $org, 'email' => $email !== '' ? $email : "person{$n}@schule.example"])->save();

        return $user;
    }

    private function service(): AccountRequests
    {
        return app(AccountRequests::class);
    }

    /** Token aus der zuletzt eingereihten Mail der Art. */
    private function tokenFrom(string $kind): string
    {
        $mail = Mail::queued(AccountRequestMail::class, fn (AccountRequestMail $m) => $m->kind === $kind)->last();
        $this->assertNotNull($mail, "Mail «{$kind}» fehlt.");

        return Str::afterLast((string) $mail->url, '/');
    }

    /** @param  callable(): mixed  $step */
    private function assertDenied(callable $step, string $message): void
    {
        try {
            $step();
            $this->fail('Erwartet: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, implode(' ', $e->validator->errors()->all()));
        }
    }

    /** Formular mit leerem Honeypot und gültigem Zeitpunkt (Spam-Schutz ist Pflicht, RG2). */
    private function registerRequest(): Request
    {
        $fields = SpamGuard::fields();

        return Request::create('/registrieren', 'POST', [SpamGuard::HONEYPOT_FIELD => '', SpamGuard::TIME_FIELD => $fields['time'] ?? ''],
            server: ['REMOTE_ADDR' => '192.0.2.10']);
    }

    /** #520: Der Host der Anfrage steht nie in der Mail. */
    public function test_link_nennt_die_eingerichtete_adresse(): void
    {
        config(['app.url' => 'https://modul.schule.example/']);
        URL::forceRootUrl('https://fremd.example');
        $this->assertSame('sent', $this->service()->invite($this->user('1', 'inviter'), 'neu@schule.example', 'reader'));
        Mail::assertQueued(AccountRequestMail::class, fn (AccountRequestMail $m): bool => str_starts_with((string) $m->url, 'https://modul.schule.example/'));
    }

    public function test_aus_ohne_einstellung_und_ohne_datenschutzhinweis(): void
    {
        $this->enable('off');
        $this->assertSame('off', AccountRequests::mode());
        $this->enable('approval', '');
        $this->assertSame('off', AccountRequests::mode());
        $this->assertDenied(fn () => $this->service()->invite($this->user('1', 'inviter'), 'neu@schule.example', 'reader'), 'ausgeschaltet');
        $this->assertDenied(fn () => $this->service()->register($this->registerRequest(), 'neu@schule.example'), 'nicht offen');
    }

    public function test_einladung_annehmen_legt_konto_mit_rolle_an_und_link_gilt_einmal(): void
    {
        $inviter = $this->user('1', 'inviter');
        $this->assertSame('sent', $this->service()->invite($inviter, ' Neu@Schule.example ', 'editor'));

        $row = AccountRequest::query()->sole();
        $this->assertSame('invited', $row->status);
        $this->assertSame('neu@schule.example', $row->email);
        $this->assertNotSame('neu@schule.example', DB::table('account_requests')->value('email'), 'Adresse liegt verschlüsselt');
        $this->assertTrue($row->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));

        $token = $this->tokenFrom('invitation');
        $this->assertSame(hash('sha256', $token), $row->token_hash, 'nur der Hash liegt in der Tabelle');
        $this->assertSame(['kind' => 'invitation', 'organization_id' => self::ORG_A, 'role' => 'editor', 'privacy_notice_version' => '2026-12'],
            $this->service()->inspect($token));

        $account = $this->service()->accept($token, function (Authenticatable $account): void {
            $account->forceFill(['password' => 'gesetzt'])->save();
        });
        $this->assertInstanceOf(ArUser::class, $account);
        $this->assertSame('editor', $account->role);
        $this->assertSame(self::ORG_A, $account->organization_id);
        $this->assertSame('gesetzt', $account->password);
        $this->assertSame('2026-12', $account->privacy_notice_version);

        $row->refresh();
        $this->assertSame('accepted', $row->status);
        $this->assertNull($row->email);
        $this->assertNull($row->email_hash);
        $this->assertNull($row->token_hash);
        $this->assertNull($this->service()->inspect($token));
        $this->assertDenied(fn () => $this->service()->accept($token), 'ungültig oder abgelaufen');
        $this->assertSame(1, ArUser::query()->where('email', 'neu@schule.example')->count());
    }

    public function test_einladung_innerhalb_der_organisation_meldet_bestehendes_konto_und_offene_anfrage(): void
    {
        $inviter = $this->user('1', 'inviter');
        $this->user('2', 'reader', self::ORG_A, 'vorhanden@schule.example');
        $this->user('3', 'reader', self::ORG_B, 'andere@schule.example');

        $this->assertSame('exists', $this->service()->invite($inviter, 'vorhanden@schule.example', 'reader'));
        // Konto einer anderen Organisation bleibt unsichtbar (RG9)
        $this->assertSame('sent', $this->service()->invite($inviter, 'andere@schule.example', 'reader'));
        $this->assertSame('open', $this->service()->invite($inviter, 'andere@schule.example', 'reader'));
        Mail::assertQueuedCount(1);
    }

    public function test_einladung_braucht_recht_aktive_person_und_erlaubte_rolle(): void
    {
        $this->assertDenied(fn () => $this->service()->invite($this->user('1', 'reader'), 'neu@schule.example', 'reader'), 'fehlt das Recht');
        $inactive = $this->user('2', 'inviter');
        $inactive->forceFill(['active' => false])->save();
        $this->assertDenied(fn () => $this->service()->invite($inactive, 'neu@schule.example', 'reader'), 'fehlt das Recht');
        $this->assertDenied(fn () => $this->service()->invite($this->user('3', 'inviter'), 'neu@schule.example', 'superuser'), 'nicht vergeben');
        $this->assertDenied(fn () => $this->service()->invite($this->user('4', 'inviter'), 'keine-adresse', 'reader'), 'gültige E-Mail-Adresse');
        $this->assertSame(0, AccountRequest::query()->count());
    }

    public function test_rolle_mit_vier_augen_pflicht_braucht_zweite_person(): void
    {
        $admin = $this->user('1', 'admin');
        $this->assertSame('pending_approval', $this->service()->invite($admin, 'leitung@schule.example', 'admin'));
        Mail::assertNothingQueued();
        $request = AccountRequest::query()->sole();
        $this->assertNull($request->token_hash);

        $this->assertDenied(fn () => $this->service()->approve($admin, $request), 'zweite Person');
        $this->assertDenied(fn () => $this->service()->reject($admin, $request), 'widerrufen');
        $this->assertDenied(fn () => $this->service()->approve($this->user('2', 'inviter'), $request), 'fehlt das Recht');

        $second = $this->user('3', 'approver');
        $this->service()->approve($second, $request, 'reader');   // Rolle der Einladung bleibt
        $request->refresh();
        $this->assertSame('invited', $request->status);
        $this->assertSame('admin', $request->role);
        $this->assertSame($second->id, $request->decided_by_id);

        $account = $this->service()->accept($this->tokenFrom('invitation'));
        $this->assertSame('admin', $account->role);
    }

    public function test_selbstregistrierung_ohne_opt_in_kein_zugang_ohne_freigabe_kein_konto(): void
    {
        $this->enable('approval');
        $this->service()->register($this->registerRequest(), 'neu@schule.example', null, self::ORG_A);
        $request = AccountRequest::query()->sole();
        $this->assertSame('unconfirmed', $request->status);
        $this->assertSame('2026-12', $request->privacy_notice_version);
        $confirm = $this->tokenFrom('confirm');

        // Bestätigungslink ist kein Aktivierungslink
        $this->assertNull($this->service()->inspect($confirm));
        $this->assertDenied(fn () => $this->service()->accept($confirm), 'ungültig oder abgelaufen');

        $this->assertNull($this->service()->confirm($confirm));
        $this->assertSame('pending_approval', $request->refresh()->status);
        $this->assertDenied(fn () => $this->service()->confirm($confirm), 'ungültig oder abgelaufen');
        $this->assertSame(0, ArUser::query()->where('email', 'neu@schule.example')->count());

        $approver = $this->user('1', 'approver');
        $this->assertSame([$request->id], $this->service()->open($approver)->pluck('id')->all());
        $this->assertDenied(fn () => $this->service()->approve($approver, $request), 'Rolle wählen');
        $this->assertDenied(fn () => $this->service()->approve($approver, $request, 'admin'), 'Rollenantrag');
        $this->service()->approve($approver, $request, 'reader');

        $account = $this->service()->accept($this->tokenFrom('activation'));
        $this->assertSame('reader', $account->role);
        $this->assertSame('2026-12', $account->privacy_notice_version);
        $this->assertNull($request->refresh()->email);
    }

    public function test_stufe_offen_vergibt_nur_die_tiefste_rolle(): void
    {
        $this->enable('open');
        $this->service()->register($this->registerRequest(), 'offen@schule.example', null, self::ORG_B);
        $activation = $this->service()->confirm($this->tokenFrom('confirm'));
        $this->assertIsString($activation);
        Mail::assertQueuedCount(1);   // keine zweite Mail

        $account = $this->service()->accept($activation);
        $this->assertSame('reader', $account->role);
        $this->assertSame(self::ORG_B, $account->organization_id);
    }

    public function test_gleiche_antwort_fuer_bestehende_und_neue_adresse(): void
    {
        $this->enable('approval');
        config(['eduksx.account_requests.display_name' => true]);
        $this->user('1', 'reader', self::ORG_A, 'vorhanden@schule.example');
        app(Settings::class)->set(['accounts.allowed_domains' => 'schule.example']);
        app()->forgetScopedInstances();

        // register() hat keinen Rückgabewert und wirft in keinem der drei Fälle
        foreach (['vorhanden@schule.example', 'neu@schule.example', 'fremd@andere.example'] as $email) {
            $this->service()->register($this->registerRequest(), $email, 'Erfundene Person', self::ORG_A);
        }
        // nur die neue Adresse in einer erlaubten Domäne erhält einen Link
        Mail::assertQueuedCount(1);
        Mail::assertQueued(AccountRequestMail::class, fn (AccountRequestMail $m) => $m->hasTo('neu@schule.example'));
        $this->assertSame(1, AccountRequest::query()->count());
        $this->assertSame('Erfundene Person', AccountRequest::query()->sole()->display_name);

        // dieselbe Adresse erneut: keine zweite Anfrage, keine zweite Mail, gleiche Antwort
        $this->service()->register($this->registerRequest(), 'neu@schule.example', 'Erfundene Person', self::ORG_A);
        Mail::assertQueuedCount(1);
    }

    public function test_begrenzung_je_adresse_verwirft_still(): void
    {
        $this->enable('approval');
        config(['eduksx.account_requests.limits.registrations_per_address' => [2, 3600]]);
        for ($i = 0; $i < 4; $i++) {
            $this->service()->register($this->registerRequest(), 'flut@schule.example');
            AccountRequest::query()->delete();
        }
        Mail::assertQueuedCount(2);

        config(['eduksx.account_requests.limits.invitations_per_actor' => [1, 86400]]);
        $inviter = $this->user('1', 'inviter');
        $this->service()->invite($inviter, 'eins@schule.example', 'reader');
        $this->assertDenied(fn () => $this->service()->invite($inviter, 'zwei@schule.example', 'reader'), 'Zu viele Einladungen');
    }

    public function test_spam_schutz_weist_ab(): void
    {
        $this->enable('approval');
        $request = $this->registerRequest();
        $request->merge(['eduksx_website' => 'http://spam.example']);
        $this->expectException(ValidationException::class);
        $this->service()->register($request, 'neu@schule.example');
    }

    public function test_ablehnung_neutral_ohne_sperre_und_angaben_geloescht(): void
    {
        $this->enable('approval');
        config(['eduksx.account_requests.display_name' => true]);
        $this->service()->register($this->registerRequest(), 'nein@schule.example', 'Erfundene Person');
        $this->service()->confirm($this->tokenFrom('confirm'));
        $request = AccountRequest::query()->sole();

        $this->service()->reject($this->user('1', 'approver', null), $request);
        $request->refresh();
        $this->assertSame('rejected', $request->status);
        $this->assertNull($request->email);
        $this->assertNull($request->email_hash);
        $this->assertNull($request->display_name);
        $rejected = Mail::queued(AccountRequestMail::class, fn (AccountRequestMail $m) => $m->kind === 'rejected')->sole();
        $this->assertNull($rejected->url);
        $this->assertTrue($rejected->hasTo('nein@schule.example'));

        // keine Sperre: dieselbe Adresse kann erneut anfragen
        $this->service()->register($this->registerRequest(), 'nein@schule.example', 'Erfundene Person');
        $this->assertSame(1, AccountRequest::query()->where('status', 'unconfirmed')->count());
    }

    public function test_verfall_loescht_angaben_und_aufraeumen_nach_30_tagen(): void
    {
        $this->enable('approval');
        $this->service()->register($this->registerRequest(), 'spaet@schule.example');
        $this->service()->invite($this->user('1', 'inviter'), 'eingeladen@schule.example', 'reader');

        $this->travel(8)->days();
        $this->assertSame(2, $this->service()->expireOverdue());
        $this->assertSame(0, AccountRequest::query()->where('status', 'unconfirmed')->count(), 'unbestätigt ganz gelöscht');
        $expired = AccountRequest::query()->sole();
        $this->assertSame('expired', $expired->status);
        $this->assertNull($expired->email);
        $this->assertNull($expired->token_hash);

        $this->travel(29)->days();
        $this->assertSame(0, AccountRequests::prune());
        $this->travel(2)->days();
        Artisan::call('eduksx:kontoanfragen', ['--prune' => true]);
        $this->assertSame(0, AccountRequest::query()->count());
    }

    public function test_mandantentrennung_der_anfragen(): void
    {
        $this->enable('approval');
        $this->service()->register($this->registerRequest(), 'a@schule.example', null, self::ORG_A);
        $this->service()->confirm($this->tokenFrom('confirm'));
        $this->service()->register($this->registerRequest(), 'plattform@schule.example');
        $this->service()->confirm($this->tokenFrom('confirm'));
        $requestA = AccountRequest::query()->where('organization_id', self::ORG_A)->sole();

        $approverB = $this->user('1', 'approver', self::ORG_B);
        $this->assertCount(0, $this->service()->open($approverB));
        $this->assertDenied(fn () => $this->service()->approve($approverB, $requestA, 'reader'), 'gibt es nicht');
        $this->assertDenied(fn () => $this->service()->reject($approverB, $requestA), 'gibt es nicht');

        // ohne Organisation nur Anfragen der Plattform, mit Plattformrollen (R10)
        $platform = $this->user('2', 'approver', null);
        $this->assertSame([null], $this->service()->open($platform)->pluck('organization_id')->all());
        $platformRequest = AccountRequest::query()->whereNull('organization_id')->sole();
        $this->assertDenied(fn () => $this->service()->approve($platform, $platformRequest, 'reader'), 'nicht vergeben');
        $this->service()->approve($platform, $platformRequest, 'platform_operator');

        $this->assertCount(1, $this->service()->open($this->user('3', 'approver', self::ORG_A)));
    }

    public function test_offene_anfrage_je_adresse_und_organisation_eindeutig(): void
    {
        $inviter = $this->user('1', 'inviter');
        $this->service()->invite($inviter, 'doppelt@schule.example', 'reader');
        $row = AccountRequest::query()->sole();
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('account_requests')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => self::ORG_A, 'kind' => 'invitation', 'status' => 'invited',
            'email' => 'x', 'email_hash' => $row->email_hash, 'role' => 'reader', 'expires_at' => now()->addDay(),
        ]));
    }

    public function test_widerruf_durch_einladende_person(): void
    {
        $inviter = $this->user('1', 'inviter');
        $this->service()->invite($inviter, 'zurueck@schule.example', 'reader');
        $token = $this->tokenFrom('invitation');
        $request = AccountRequest::query()->sole();

        $this->assertDenied(fn () => $this->service()->revoke($this->user('2', 'inviter'), $request), 'fehlt das Recht');
        $this->service()->revoke($inviter, $request);
        $this->assertSame('revoked', $request->refresh()->status);
        $this->assertNull($request->email);
        $this->assertDenied(fn () => $this->service()->accept($token), 'ungültig oder abgelaufen');
    }

    public function test_konto_nicht_anlegbar_beendet_die_anfrage_neutral(): void
    {
        $this->service()->invite($this->user('1', 'inviter'), 'spaeter@schule.example', 'reader');
        $token = $this->tokenFrom('invitation');
        $this->user('2', 'reader', self::ORG_B, 'spaeter@schule.example');   // Adresse inzwischen vergeben

        $this->assertDenied(fn () => $this->service()->accept($token), 'ungültig oder abgelaufen');
        $this->assertSame('revoked', AccountRequest::query()->sole()->status);
    }

    public function test_protokoll_ohne_adresse_hash_und_token_mit_fristen(): void
    {
        $this->enable('approval');
        $this->service()->invite($this->user('1', 'inviter'), 'protokoll@schule.example', 'reader');
        $this->service()->accept($this->tokenFrom('invitation'));
        $this->service()->register($this->registerRequest(), 'zwei@schule.example', null, self::ORG_A);
        $this->service()->confirm($this->tokenFrom('confirm'));
        $this->service()->reject($this->user('2', 'approver'), AccountRequest::query()->where('status', 'pending_approval')->sole());

        $rows = DB::table('security_events')->where('action', 'like', 'accounts.%')->orderBy('id')->get();
        $this->assertSame(['accounts.invited', 'accounts.created', 'accounts.request_rejected'], $rows->pluck('action')->all());
        foreach ($rows as $row) {
            $this->assertSame('account_request', $row->target_type);
            $json = (string) $row->details;
            $this->assertStringNotContainsString('@', $json);
            $this->assertStringNotContainsString('schule', $json);
        }
        $this->assertSame('roles', SecurityRetention::category('accounts.request_rejected'));
        $this->assertSame('roles', SecurityRetention::category('accounts.request_approved'));
        $this->assertSame('security', SecurityRetention::category('accounts.invited'));
    }

    public function test_geloeschtes_konto_verschwindet_aus_den_anfragen(): void
    {
        $inviter = $this->user('1', 'inviter');
        $this->service()->invite($inviter, 'verweis@schule.example', 'reader');
        foreach (DB::connection()->getDriverName() === 'pgsql' ? ['requested_by_id', 'decided_by_id'] : [] as $column) {
            DB::statement("alter table account_requests alter column {$column} type uuid using {$column}::uuid");   // so legt es ein Modul an (#696)
        }
        $this->assertSame(1, AccountRequests::forgetAccount(strtoupper($inviter->id)));
        $this->assertNull(AccountRequest::query()->sole()->requested_by_id);
    }

    public function test_datenklassen_beschreibungen_und_mails_ohne_hidden_felder(): void
    {
        $this->assertSame([], array_values(array_diff(Schema::getColumnListing('account_requests'), array_keys(DataClasses::CORE['account_requests']))));
        $this->service()->invite($this->user('1', 'inviter'), 'versteckt@schule.example', 'reader');
        $json = AccountRequest::query()->sole()->toJson();
        $this->assertStringNotContainsString('versteckt', $json);
        $this->assertStringNotContainsString('email_hash', $json);

        $mail = Mail::queued(AccountRequestMail::class)->sole();
        $html = $mail->render();
        $this->assertStringContainsString('Nicht angefordert?', $html);
        $this->assertStringContainsString('7 Tage', $html);
        $this->assertStringNotContainsString('versteckt', $html);
    }

    public function test_spam_schutz_ist_pflicht_und_form_wird_geprueft(): void
    {
        $this->enable('approval');
        config(['eduksx.spam.provider' => 'none']);
        $this->assertDenied(fn () => $this->service()->register($this->registerRequest(), 'neu@schule.example'), 'Spam-Schutz');
        config(['eduksx.spam.provider' => 'honeypot', 'eduksx.account_requests.display_name' => true]);
        $this->assertDenied(fn () => $this->service()->register($this->registerRequest(), 'neu@schule.example', ' '), 'Namen angeben');
        $this->assertDenied(fn () => $this->service()->register($this->registerRequest(), 'neu@schule.example', 'Name<b>'), 'Namen angeben');
        $this->assertDenied(fn () => $this->service()->register($this->registerRequest(), 'neu@schule.example', 'Name', 'keine-uuid'), 'Organisation');
        $this->assertSame(0, AccountRequest::query()->count());
    }

    public function test_organisation_ohne_registrierung_verwirft_still(): void
    {
        $this->enable('approval');
        $this->service()->register($this->registerRequest(), 'neu@schule.example', null, '0193a1b2-0000-7000-8000-0000000000ff');
        $this->assertSame(0, AccountRequest::query()->count());
        Mail::assertNothingQueued();
    }

    public function test_ohne_echte_warteschlange_nur_einladung(): void
    {
        config(['eduksx.account_requests.allow_sync_queue' => false]);
        $this->enable('approval');
        $this->assertSame('invitation', AccountRequests::mode());
        $this->assertFalse(AccountRequests::asyncQueue());
        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
        $this->assertTrue(AccountRequests::asyncQueue());
        $this->assertSame('approval', AccountRequests::mode());
    }

    public function test_stufe_aus_sperrt_freigabe_link_und_annahme(): void
    {
        $this->service()->invite($this->user('1', 'inviter'), 'aus@schule.example', 'reader');
        $token = $this->tokenFrom('invitation');
        $request = AccountRequest::query()->sole();
        $this->enable('off');
        $this->assertNull($this->service()->inspect($token));
        $this->assertDenied(fn () => $this->service()->accept($token), 'ungültig oder abgelaufen');
        $this->assertDenied(fn () => $this->service()->approve($this->user('2', 'approver'), $request), 'ausgeschaltet');
        $this->assertDenied(fn () => $this->service()->confirm($token), 'ungültig oder abgelaufen');
    }

    public function test_widerruf_durch_freigabe_recht_und_einsicht_nur_eigener_einladungen(): void
    {
        $this->enable('approval');
        $inviter = $this->user('1', 'inviter');
        $other = $this->user('2', 'inviter');
        $this->service()->invite($inviter, 'eigen@schule.example', 'reader');
        $this->service()->invite($other, 'fremd@schule.example', 'reader');
        $this->service()->register($this->registerRequest(), 'reg@schule.example', null, self::ORG_A);
        $this->service()->confirm($this->tokenFrom('confirm'));

        $this->assertSame(['invitation'], $this->service()->open($inviter)->pluck('kind')->all());
        $this->assertCount(3, $this->service()->open($this->user('3', 'approver')));
        $this->assertDenied(fn () => $this->service()->open($this->user('4', 'reader')), 'fehlt das Recht');

        $foreign = AccountRequest::query()->where('requested_by_id', $other->id)->sole();
        $this->service()->revoke($this->user('5', 'approver'), $foreign);
        $this->assertSame('revoked', $foreign->refresh()->status);
        $this->assertDenied(fn () => $this->service()->revoke($inviter, $foreign), 'erledigt');
    }

    public function test_bestaetigte_einladung_behaelt_geltungsbereiche(): void
    {
        $this->service()->invite($this->user('1', 'admin'), 'bereich@schule.example', 'admin', ['class-3a']);
        $request = AccountRequest::query()->sole();
        $this->service()->approve($this->user('2', 'approver'), $request, 'reader', ['alles']);
        $this->assertSame(['class-3a'], $request->refresh()->scopes);
    }

    public function test_tiefste_rolle_muss_vergebbar_sein(): void
    {
        $this->enable('open');
        $this->service()->register($this->registerRequest(), 'falsch@schule.example', null, self::ORG_A);
        $this->app->bind(AccountProvisioning::class, ArBadProvisioning::class);
        $this->expectException(\LogicException::class);
        $this->service()->confirm($this->tokenFrom('confirm'));
    }

    public function test_mail_kennt_nur_feste_arten_und_befehl_ohne_tabelle(): void
    {
        try {
            new AccountRequestMail('werbung');
            $this->fail('Unbekannte Art erwartet');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        Schema::drop('account_requests');
        $this->assertSame('off', AccountRequests::mode());
        $this->assertSame(0, AccountRequests::expireOverdue());
        $this->assertSame(0, AccountRequests::prune());
        $this->assertSame(0, AccountRequests::forgetAccount('0193a1b2-0000-7000-8000-000000000001'));
        $this->artisan('eduksx:kontoanfragen', ['--prune' => true])->expectsOutputToContain('Tabelle fehlt')->assertSuccessful();
    }
}

/** Kontomodell mit falscher tiefster Rolle (Fehlkonfiguration des Moduls). */
final class ArBadProvisioning implements AccountProvisioning
{
    public function __construct(private readonly ArProvisioning $inner = new ArProvisioning) {}

    public function organizationId(Authenticatable $actor): ?string
    {
        return $this->inner->organizationId($actor);
    }

    public function isActive(Authenticatable $actor): bool
    {
        return $this->inner->isActive($actor);
    }

    public function exists(string $email, ?string $organizationId): bool
    {
        return $this->inner->exists($email, $organizationId);
    }

    public function assignableRoles(?string $organizationId): array
    {
        return $this->inner->assignableRoles($organizationId);
    }

    public function acceptsRegistration(?string $organizationId): bool
    {
        return true;
    }

    public function lowestRole(?string $organizationId): string
    {
        return 'admin';   // Vier-Augen-Pflicht: unzulässig
    }

    public function create(NewAccount $account): ?Authenticatable
    {
        return $this->inner->create($account);
    }
}

/** Erfundenes Konto des Moduls. */
final class ArUser extends User
{
    protected $table = 'ar_users';

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];
}

/** Kontomodell des Moduls für den Test. */
final class ArProvisioning implements AccountProvisioning
{
    public function organizationId(Authenticatable $actor): ?string
    {
        return $actor->organization_id;
    }

    public function isActive(Authenticatable $actor): bool
    {
        return (bool) ArUser::query()->whereKey($actor->getAuthIdentifier())->value('active');
    }

    public function exists(string $email, ?string $organizationId): bool
    {
        return ArUser::query()->where('email', $email)->where('organization_id', $organizationId)->exists();
    }

    public function assignableRoles(?string $organizationId): array
    {
        return $organizationId === null ? ['platform_operator'] : ['reader', 'editor', 'admin'];
    }

    public function acceptsRegistration(?string $organizationId): bool
    {
        return $organizationId !== '0193a1b2-0000-7000-8000-0000000000ff';
    }

    public function lowestRole(?string $organizationId): string
    {
        return $organizationId === null ? 'platform_operator' : 'reader';
    }

    public function create(NewAccount $account): ?Authenticatable
    {
        if (ArUser::query()->where('email', $account->email)->exists()) {
            return null;
        }
        $user = new ArUser;
        $user->forceFill(['id' => (string) Str::uuid(), 'email' => $account->email, 'role' => $account->role,
            'organization_id' => $account->organizationId, 'privacy_notice_version' => $account->privacyNoticeVersion])->save();

        return $user;
    }
}
