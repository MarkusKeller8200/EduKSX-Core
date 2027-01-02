<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Mail\MicrosoftSignIn;
use EduKSX\Core\Mail\MicrosoftSignInExpired;
use EduKSX\Core\Mail\MicrosoftSignInResult;
use EduKSX\Core\Mail\Transport\AuthenticationFailed;
use EduKSX\Core\Mail\Transport\GraphAccountTransport;
use EduKSX\Core\Mail\Transport\OAuthTransport;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;

/** «Mit Microsoft anmelden» für das Versandkonto (#695): Anmeldung, Zustimmung, Erneuerung, Ablauf. */
final class MicrosoftSignInTest extends TestCase
{
    use RefreshDatabase;

    private const APP = '11111111-2222-3333-4444-555555555555';

    private const TENANT = '99999999-8888-7777-6666-555555555555';

    private const BASE = '/admin/mail-connections';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['history', 'mail', 'mail-connections', 'security'] as $folder) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$folder);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('mail.default', 'array');
        $app['config']->set('eduksx.mail.routes', true);
        $app['config']->set('eduksx.mail.middleware', ['web']);
        $app['config']->set('eduksx.mail.microsoft_app', ['client_id' => self::APP, 'client_secret' => 'betrieb-geheim']);
        $app['config']->set('eduksx.mail.microsoft_return_path', '/admin/mail');
    }

    protected function setUp(): void
    {
        parent::setUp();
        MailLog::flush();   // merkt sich über Tests hinweg, ob es die Tabelle gibt
        app()->forgetInstance('eduksx.mail.applied');
    }

    /** @param  array<string, mixed>  $overrides */
    private function account(array $overrides = []): MailConnection
    {
        return MailConnections::create($overrides + ['name' => 'Microsoft 365', 'provider' => 'microsoft', 'auth_method' => 'account', 'from_address' => 'Versand@schule.example']);
    }

    /** @return array<string, string> Angaben der Adresse bei Microsoft */
    private function begin(MailConnection $c, bool $consent = false): array
    {
        $url = (string) $this->postJson(self::BASE."/{$c->id}/microsoft", ['admin_consent' => $consent])->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> */
        return $query + ['_path' => (string) parse_url($url, PHP_URL_PATH)];
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $response
     */
    private function microsoftAnswers(string $nonce, array $claims = [], array $response = []): void
    {
        $part = fn (array $data): string => JWT::urlsafeB64Encode((string) json_encode($data));
        Http::fake(['login.microsoftonline.com/*' => Http::response($response + [
            'access_token' => 'zugriff-1', 'refresh_token' => 'erneuern-1', 'expires_in' => 3600, 'scope' => 'openid profile email https://graph.microsoft.com/Mail.Send',
            'id_token' => $part(['alg' => 'RS256']).'.'.$part($claims + ['aud' => self::APP, 'tid' => self::TENANT, 'nonce' => $nonce, 'preferred_username' => 'versand@schule.example']).'.x',
        ])]);
    }

    private function signedIn(): MailConnection
    {
        $c = $this->account();
        MailConnections::connectAccount($c, self::TENANT, 'erneuern-1');

        return MailConnections::find($c->id);
    }

    /** @return list<string> */
    private function actions(): array
    {
        return array_values(array_map(strval(...), DB::table('security_events')->orderBy('id')->pluck('action')->all()));
    }

    public function test_sign_in_connects_the_sending_account(): void
    {
        $c = $this->account();
        $this->assertTrue($c->toPublicArray()['sign_in_required']);
        $query = $this->begin($c);

        $this->assertSame('/organizations/oauth2/v2.0/authorize', $query['_path']);
        $this->assertSame('openid profile email offline_access https://graph.microsoft.com/Mail.Send', $query['scope']);
        $this->assertSame('select_account', $query['prompt']);
        $this->assertSame('versand@schule.example', $query['login_hint']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('http://localhost/admin/mail-connections/microsoft/callback', $query['redirect_uri']);

        $this->microsoftAnswers($query['nonce']);
        $this->get(self::BASE.'/microsoft/callback?code=c1&state='.$query['state'])
            ->assertRedirect('/admin/mail?mail_sign_in=connected&connection='.$c->id)->assertHeader('Referrer-Policy', 'no-referrer');

        Http::assertSent(fn (HttpRequest $r): bool => $r['grant_type'] === 'authorization_code' && $r['code'] === 'c1' && $r['client_secret'] === 'betrieb-geheim'
            && JWT::urlsafeB64Encode(hash('sha256', (string) $r['code_verifier'], true)) === $query['code_challenge']);
        $c = MailConnections::find($c->id);
        $this->assertFalse($c->signInRequired());
        $this->assertSame(self::TENANT, $c->tenant_id);
        $this->assertSame('erneuern-1', $c->secret('refresh_token'));
        $raw = json_encode([DB::table('mail_connections')->get(), DB::table('data_changes')->get(), DB::table('security_events')->get(), $c->toPublicArray()]);
        foreach (['erneuern-1', 'zugriff-1', 'betrieb-geheim'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $raw);
        }
        $this->assertStringNotContainsString('versand@schule.example', (string) json_encode(DB::table('security_events')->get()));
        $this->assertSame(['mail.connection_created', 'mail.connection_signed_in'], $this->actions());

        // derselbe Rücksprung gilt nur einmal
        $this->get(self::BASE.'/microsoft/callback?code=c1&state='.$query['state'])->assertRedirect('/admin/mail?mail_sign_in=expired');
    }

    public function test_admin_consent_leads_straight_to_the_sign_in(): void
    {
        $c = $this->account(['tenant_id' => 'schule.example']);
        $query = $this->begin($c, consent: true);
        $this->assertSame('/schule.example/v2.0/adminconsent', $query['_path']);
        $this->assertStringContainsString('Mail.Send', $query['scope']);

        $target = (string) $this->get(self::BASE.'/microsoft/callback?admin_consent=True&tenant=fremd&state='.$query['state'])->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://login.microsoftonline.com/schule.example/oauth2/v2.0/authorize?', $target);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $next);
        $this->assertNotSame($query['state'], $next['state']);
        $this->assertSame('schule.example', MailConnections::find($c->id)->tenant_id, 'Mandant aus dem Rücksprung ist fälschbar');

        $this->microsoftAnswers((string) $next['nonce']);
        $this->get(self::BASE.'/microsoft/callback?code=c2&state='.$next['state'])->assertRedirect('/admin/mail?mail_sign_in=connected&connection='.$c->id);
        $this->assertSame(['mail.connection_created', 'mail.connection_admin_consent_reported', 'mail.connection_signed_in'], $this->actions());
    }

    /** @return array<string, array{bool, array<string, string>, MicrosoftSignInResult}> */
    public static function refusals(): array
    {
        return [
            'Abbruch' => [false, ['error' => 'access_denied'], MicrosoftSignInResult::Denied],
            'Zustimmung nötig' => [false, ['error' => 'access_denied', 'error_description' => 'AADSTS90094: admin'], MicrosoftSignInResult::AdminConsentRequired],
            'Zustimmung fehlt' => [false, ['error' => 'consent_required'], MicrosoftSignInResult::AdminConsentRequired],
            'Zustimmung abgelehnt' => [true, ['error' => 'consent_required', 'admin_consent' => 'True'], MicrosoftSignInResult::Denied],
            'Störung' => [false, ['error' => 'temporarily_unavailable'], MicrosoftSignInResult::Unavailable],
            'unbekannt' => [false, ['error' => 'invalid_request'], MicrosoftSignInResult::Failed],
            'Zustimmung ohne Ergebnis' => [true, [], MicrosoftSignInResult::Failed],
            'ohne Code' => [false, [], MicrosoftSignInResult::Failed],
        ];
    }

    /** @param  array<string, string>  $answer */
    #[DataProvider('refusals')]
    public function test_refusal_has_a_fixed_code(bool $consent, array $answer, MicrosoftSignInResult $result): void
    {
        Http::fake();
        $c = $this->account();
        $state = $this->begin($c, $consent)['state'];

        $this->get(self::BASE.'/microsoft/callback?'.http_build_query($answer + ['state' => $state]))
            ->assertRedirect('/admin/mail?mail_sign_in='.$result->value.'&connection='.$c->id);

        Http::assertNothingSent();
        $this->assertTrue(MailConnections::find($c->id)->signInRequired());
        $this->assertSame('mail.connection_sign_in_failed', $this->actions()[1]);
        $this->assertStringNotContainsString('AADSTS', (string) json_encode(DB::table('security_events')->get()));
        $this->assertNotSame('', $result->text());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: MicrosoftSignInResult, 3?: string|null}> */
    public static function unusable(): array
    {
        return [
            'anderes Konto' => [['preferred_username' => 'admin@schule.example'], [], MicrosoftSignInResult::WrongAccount],
            'Adresse statt Anmeldename' => [['preferred_username' => 'versand@schule.onmicrosoft.com', 'email' => 'Versand@Schule.example'], [], MicrosoftSignInResult::Connected, 'schule.example'],
            'Adresse aus unbekanntem Mandanten' => [['preferred_username' => 'x@fremd.example', 'email' => 'versand@schule.example'], [], MicrosoftSignInResult::WrongAccount, null],
            'fremde App' => [['aud' => 'andere'], [], MicrosoftSignInResult::Failed],
            'falsche nonce' => [['nonce' => 'alt'], [], MicrosoftSignInResult::Failed],
            'ohne Mandant' => [['tid' => null], [], MicrosoftSignInResult::Failed],
            'ohne Refresh-Token' => [[], ['refresh_token' => null], MicrosoftSignInResult::Failed],
            'unlesbares ID-Token' => [[], ['id_token' => 'a.%%%.c'], MicrosoftSignInResult::Failed],
            'ohne Recht zum Senden' => [[], ['scope' => 'openid Mail.Send.Shared'], MicrosoftSignInResult::Denied],
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $response
     */
    #[DataProvider('unusable')]
    public function test_only_the_sender_account_is_stored(array $claims, array $response, MicrosoftSignInResult $result, ?string $tenant = null): void
    {
        $c = $this->account(['tenant_id' => $tenant]);
        $query = $this->begin($c);
        $this->microsoftAnswers($query['nonce'], $claims, $response);

        $this->get(self::BASE.'/microsoft/callback?code=c&state='.$query['state'])->assertRedirect('/admin/mail?mail_sign_in='.$result->value.'&connection='.$c->id);

        $this->assertSame($result !== MicrosoftSignInResult::Connected, MailConnections::find($c->id)->signInRequired());
    }

    public function test_token_endpoint_errors(): void
    {
        foreach ([[503, [], 'unavailable'], [429, [], 'unavailable'], [400, ['error' => 'consent_required'], 'admin_consent_required'], [401, ['error' => 'invalid_client'], 'failed'], [0, [], 'unavailable']] as [$status, $body, $result]) {
            Http::swap(new Factory);
            Http::fake(fn () => $status === 0 ? throw new ConnectionException('weg') : Http::response($body, $status));
            $c = $this->account();
            $state = $this->begin($c)['state'];
            $this->get(self::BASE.'/microsoft/callback?code=c&state='.$state)->assertRedirect('/admin/mail?mail_sign_in='.$result.'&connection='.$c->id);
        }
    }

    public function test_return_is_bound_to_session_time_person_and_app(): void
    {
        Http::fake();
        $c = $this->account();
        $expired = '/admin/mail?mail_sign_in=expired';
        $this->get(self::BASE.'/microsoft/callback?code=c&state=fremd')->assertRedirect($expired);
        $this->assertSame('mail.connection_sign_in_failed', $this->actions()[1]);
        $this->get(self::BASE.'/microsoft/callback?code=c&state[]=x')->assertRedirect($expired);

        $state = $this->begin($c)['state'];
        $this->travel(MicrosoftSignIn::TTL + 1)->seconds();
        $this->get(self::BASE.'/microsoft/callback?code=c&state='.$state)->assertRedirect($expired);

        $state = $this->begin($c)['state'];
        $pending = (array) session(MicrosoftSignIn::SESSION);
        $pending[$state]['actor'] = 'andere-person';
        $this->withSession([MicrosoftSignIn::SESSION => $pending])->get(self::BASE.'/microsoft/callback?code=c&state='.$state)->assertRedirect($expired);

        $state = $this->begin($c)['state'];
        MailConnections::update($c->id, ['client_id' => '22222222-2222-3333-4444-555555555555', 'client_secret' => 's'] + MailConnections::find($c->id)->toPublicArray());
        $this->get(self::BASE.'/microsoft/callback?code=c&state='.$state)->assertRedirect($expired.'&connection='.$c->id);
        Http::assertNothingSent();
    }

    public function test_start_is_refused_without_account_method_or_when_locked(): void
    {
        $app = MailConnections::create(['name' => 'App', 'provider' => 'microsoft', 'tenant_id' => 'schule.example', 'client_id' => self::APP, 'client_secret' => 's', 'from_address' => 'a@schule.example']);
        $this->assertSame('app', $app->toPublicArray()['auth_method']);
        $this->assertFalse($app->toPublicArray()['sign_in_required']);
        $this->postJson(self::BASE."/{$app->id}/microsoft")->assertStatus(409);

        $c = $this->account();
        config(['eduksx.mail.microsoft_callback' => 'gibt-es-nicht']);
        $this->assertNull(MailConnections::overview()['microsoft']['redirect_uri']);
        $this->postJson(self::BASE."/{$c->id}/microsoft")->assertStatus(409);
        config(['eduksx.mail.microsoft_callback' => 'eduksx.mail.microsoft.callback', 'eduksx.mail.microsoft_app' => []]);
        $this->postJson(self::BASE."/{$c->id}/microsoft")->assertStatus(409);   // der Betrieb hat seine App entfernt
        config(['eduksx.mail.environment' => true]);
        $this->postJson(self::BASE."/{$c->id}/microsoft")->assertStatus(409);
    }

    public function test_validation_of_own_and_shared_app(): void
    {
        $this->assertTrue(MailConnections::overview()['microsoft']['shared_app']);
        foreach ([['tenant_id' => 'common'], ['tenant_id' => 'consumers'], ['client_id' => self::APP], ['auth_method' => 'passwort']] as $input) {
            try {
                $this->account($input);
                $this->fail('Ungültig: '.json_encode($input));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        config(['eduksx.mail.microsoft_app' => ['client_id' => self::APP, 'client_secret' => null]]);
        try {
            $this->account();
            $this->fail('Ohne App des Betriebs braucht es eine eigene.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('client_id', $e->errors());
        }
        $own = $this->account(['client_id' => self::APP, 'client_secret' => 'eigen']);
        $this->assertSame(['client_secret'], $own->secretsSet());
    }

    public function test_sends_as_the_account_and_keeps_the_renewed_token_quietly(): void
    {
        $c = $this->signedIn();
        [$version, $history] = [$c->lock_version, DB::table('data_changes')->count()];
        Http::fake([
            'login.microsoftonline.com/*' => Http::sequence()->push(['access_token' => 'z1', 'refresh_token' => 'erneuern-2', 'expires_in' => 3600])->push(['access_token' => 'z2', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(null, 202),
        ]);
        MailConnections::test($c->id, 'empfang@schule.example');

        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/token' && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'erneuern-1');
        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://graph.microsoft.com/v1.0/me/sendMail' && $r->hasHeader('Authorization', 'Bearer z1'));
        $c = MailConnections::find($c->id);
        $this->assertSame('erneuern-2', $c->secret('refresh_token'));
        $this->assertSame($version + 1, $c->lock_version, 'nur «geprüft am», nicht das Token');
        $this->assertSame($history + 1, DB::table('data_changes')->count());
        $this->assertTrue(MailConnections::configured());

        // das neue Token macht den Zwischenspeicher nicht ungültig; nach dem Leeren bleibt ein nicht ersetztes Token stehen
        MailConnections::test($c->id, 'empfang@schule.example');
        Http::assertSentCount(3);
        OAuthTransport::forget($c->id);
        MailConnections::test($c->id, 'empfang@schule.example');
        $this->assertSame('erneuern-2', MailConnections::find($c->id)->secret('refresh_token'));
    }

    public function test_worker_with_the_former_account_does_not_send_as_the_new_one(): void
    {
        $worker = $this->signedIn();
        $changed = MailConnections::update($worker->id, ['from_address' => 'neu@schule.example'] + $worker->toPublicArray());
        MailConnections::connectAccount($changed, self::TENANT, 'erneuern-neu');
        Http::fake();

        $this->expectException(AuthenticationFailed::class);
        try {
            (new GraphAccountTransport($worker))->send((new Email)->from('versand@schule.example')->to('a@schule.example')->text('x'));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_unreadable_credentials_need_a_new_sign_in(): void
    {
        $c = $this->signedIn();
        DB::table('mail_connections')->where('id', $c->id)->update(['credentials' => 'mit-altem-schluessel']);
        $c = MailConnections::find($c->id);
        $this->assertTrue($c->signInRequired());

        MailConnections::connectAccount($c, self::TENANT, 'erneuern-2');
        $this->assertFalse(MailConnections::find($c->id)->signInRequired());
    }

    public function test_late_renewal_does_not_replace_a_new_sign_in(): void
    {
        $worker = $this->signedIn();
        MailConnections::connectAccount(MailConnections::find($worker->id), self::TENANT, 'neu-angemeldet');
        $stale = clone $worker;
        MailConnections::signInExpired($stale);
        MailConnections::renewSignIn($worker, 'aus-alter-anmeldung');

        $c = MailConnections::find($worker->id);
        $this->assertSame('neu-angemeldet', $c->secret('refresh_token'));
        $this->assertFalse($c->signInRequired());
    }

    public function test_expired_sign_in_is_reported_once_and_repaired_by_signing_in(): void
    {
        Event::fake([MicrosoftSignInExpired::class]);
        $c = $this->signedIn();
        DB::table('mail_connections')->where('id', $c->id)->update(['verified_at' => now()]);
        Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS50173 versand@schule.example'], 400)]);
        foreach ([1, 2] as $try) {
            try {
                MailConnections::test($c->id, 'empfang@schule.example');
                $this->fail('Ohne Anmeldung darf nichts hinausgehen.');
            } catch (ProblemException $e) {
                $this->assertStringContainsString('neu anmelden', $e->errors['to'][0]);
            }
        }
        Http::assertSentCount(1);
        Event::assertDispatchedTimes(MicrosoftSignInExpired::class, 1);
        $this->assertCount(1, array_keys($this->actions(), 'mail.connection_sign_in_expired', true));
        $this->assertTrue(MailConnections::find($c->id)->signInRequired());
        $this->assertFalse(MailConnections::configured());
        $this->assertStringContainsString('neu bei Microsoft anmelden', (string) json_encode(SystemChecks::run(), JSON_UNESCAPED_UNICODE));

        MailConnections::connectAccount(MailConnections::find($c->id), self::TENANT, 'erneuern-9');
        $this->assertFalse(MailConnections::find($c->id)->signInRequired());
        $this->assertTrue(MailConnections::configured(), 'dasselbe Konto: keine neue Testmail nötig');
    }

    public function test_outage_or_wrong_secret_does_not_void_the_sign_in(): void
    {
        $c = $this->signedIn();
        Http::fake(['login.microsoftonline.com/*' => Http::sequence()->push([], 503)->push(['error' => 'invalid_client'], 401)]);
        foreach ([1, 2] as $try) {
            try {
                MailConnections::test($c->id, 'empfang@schule.example');
                $this->fail('Muss scheitern.');
            } catch (ProblemException) {
                $this->assertFalse(MailConnections::find($c->id)->signInRequired());
            }
        }
    }

    public function test_changes_keep_or_void_the_sign_in(): void
    {
        $c = $this->signedIn();
        $c = MailConnections::update($c->id, ['name' => 'Neu', 'tenant_id' => ''] + $c->toPublicArray());
        $this->assertFalse($c->signInRequired());
        $this->assertSame(self::TENANT, $c->tenant_id);
        $fields = (string) json_encode(DB::table('security_events')->where('action', 'mail.connection_updated')->value('details'));
        $this->assertStringNotContainsString('credentials', $fields);

        foreach ([['from_address' => 'andere@schule.example'], ['tenant_id' => 'andere.example'], ['client_id' => self::APP, 'client_secret' => 'eigen'], ['remove_secrets' => ['refresh_token']],
            ['auth_method' => 'app', 'tenant_id' => 'schule.example', 'client_id' => self::APP, 'client_secret' => 'eigen']] as $change) {
            $changed = MailConnections::update($this->signedIn()->id, $change + array_diff_key($c->toPublicArray(), ['lock_version' => 0]));
            $this->assertSame('', $changed->secret('refresh_token'), (string) json_encode($change));
        }
        $this->assertFalse($changed->usesAccount());
    }

    public function test_disconnect_removes_the_token(): void
    {
        $c = $this->signedIn();
        $this->deleteJson(self::BASE."/{$c->id}/microsoft")->assertOk()->assertJson(['sign_in_required' => true, 'secrets_set' => []]);
        $this->deleteJson(self::BASE."/{$c->id}/microsoft")->assertOk();
        $this->assertCount(1, array_keys($this->actions(), 'mail.connection_signed_out', true));
    }

    public function test_without_the_migration_existing_connections_still_work(): void
    {
        (require __DIR__.'/../../../database/migrations/mail-connections/2027_01_02_000600_add_microsoft_sign_in_to_mail_connections.php')->down();
        $this->assertFalse(Schema::hasColumn('mail_connections', 'auth_method'));
        $c = MailConnections::create(['name' => 'App', 'provider' => 'microsoft', 'tenant_id' => 'schule.example', 'client_id' => self::APP, 'client_secret' => 's', 'from_address' => 'a@schule.example']);
        $c = MailConnections::update($c->id, ['name' => 'B'] + $c->toPublicArray());
        $this->assertFalse($c->signInRequired());
        $this->expectException(ProblemException::class);
        $this->account();
    }
}
