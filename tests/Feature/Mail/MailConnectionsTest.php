<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Mail\Signature;
use EduKSX\Core\Mail\TestMail;
use EduKSX\Core\Mail\Transport\GmailTransport;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\Email;

/** E-Mail-Versand als gemeinsamer Baustein (#85): Verbindungen (#88), Testmail (#89), Signatur (#90), Graph (#91), Gmail (#92). */
final class MailConnectionsTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = '11111111-2222-3333-4444-555555555555';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail-connections');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.name', 'Demo');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('eduksx.mail.routes', true);
        $app['config']->set('eduksx.mail.middleware', []);
    }

    protected function setUp(): void
    {
        parent::setUp();
        MailLog::flush();
        app()->forgetInstance('eduksx.mail.applied');
    }

    /** @param  array<string, mixed>  $overrides */
    private function smtp(array $overrides = []): MailConnection
    {
        return MailConnections::create($overrides + [
            'name' => 'Infomaniak', 'provider' => 'smtp', 'host' => 'mail.infomaniak.com', 'port' => 465,
            'encryption' => 'tls', 'username' => 'schule@example.ch', 'password' => 'geheim-123',
            'from_address' => 'schule@example.ch', 'from_name' => 'Schule',
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function logConnection(array $overrides = []): MailConnection
    {
        return MailConnections::create($overrides + ['name' => 'Protokoll', 'provider' => 'log', 'from_address' => 'noreply@schule.ch']);
    }

    private function serviceAccount(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);

        return (string) json_encode(['type' => 'service_account', 'client_email' => 'versand@projekt.iam.gserviceaccount.com', 'private_key' => $pem]);
    }

    public function test_first_connection_becomes_default_and_secrets_are_encrypted(): void
    {
        $c = $this->smtp();

        $this->assertTrue($c->is_default);
        $this->assertTrue($c->is_active);
        $raw = (string) DB::table('mail_connections')->where('id', $c->id)->value('credentials');
        $this->assertStringNotContainsString('geheim-123', $raw);
        $this->assertSame('geheim-123', MailConnections::find($c->id)->secret('password'));
        $public = $c->toPublicArray();
        $this->assertSame(['password'], $public['secrets_set']);
        $this->assertStringNotContainsString('geheim-123', (string) json_encode($public));
        $this->assertArrayNotHasKey('credentials', $c->toArray());

        $history = (string) DB::table('data_changes')->where('subject_id', $c->id)->value('changes');
        $this->assertStringNotContainsString('geheim', $history);
        $this->assertStringContainsString('"credentials":"changed"', $history);
        $this->assertStringContainsString('"from_address":"changed"', $history);
    }

    public function test_exactly_one_default_and_default_stays_active(): void
    {
        $a = $this->smtp();
        $b = $this->logConnection();
        $this->assertFalse($b->is_default);

        MailConnections::makeDefault($b->id);
        $this->assertFalse(MailConnections::find($a->id)->is_default);
        $this->assertTrue(MailConnections::find($b->id)->is_default);
        $this->assertSame($b->id, MailConnections::default()?->id);

        MailConnections::setActive($a->id, false);
        $this->assertFalse(MailConnections::find($a->id)->is_active);

        foreach ([fn () => MailConnections::setActive($b->id, false), fn () => MailConnections::delete($b->id)] as $step) {
            try {
                $step();
                $this->fail('Standard-Verbindung darf nicht ausgeschaltet oder gelöscht werden.');
            } catch (ProblemException $e) {
                $this->assertSame(409, $e->status);
            }
        }

        MailConnections::delete($a->id);
        MailConnections::delete($b->id);   // letzte Verbindung
        $this->assertSame([], MailConnections::all());
    }

    public function test_database_allows_only_one_default(): void
    {
        $this->smtp();
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('mail_connections')->insert([
            'id' => '0190a000-0000-7000-8000-0000000000bb', 'name' => 'x', 'provider' => 'log', 'is_default' => true,
            'is_active' => true, 'from_address' => 'a@b.ch', 'signature_format' => 'text', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    public function test_update_keeps_password_resets_verified_and_checks_lock_version(): void
    {
        $c = $this->smtp();
        DB::table('mail_connections')->where('id', $c->id)->update(['verified_at' => now()]);
        $c = MailConnections::find($c->id);

        $updated = MailConnections::update($c->id, ['port' => 587, 'encryption' => 'starttls', 'lock_version' => $c->lock_version] + $c->toPublicArray());
        $this->assertSame('geheim-123', $updated->secret('password'));
        $this->assertNull($updated->verified_at);
        $this->assertSame(587, $updated->port);

        $removed = MailConnections::update($c->id, ['remove_secrets' => ['password']] + $updated->toPublicArray());
        $this->assertSame([], $removed->secretsSet());

        $this->expectException(StaleModel::class);
        MailConnections::update($c->id, ['lock_version' => 0, 'name' => 'Alt'] + $removed->toPublicArray());
    }

    public function test_validation_per_provider(): void
    {
        foreach ([
            ['provider' => 'smtp', 'host' => 'x y'],
            ['provider' => 'microsoft', 'tenant_id' => 'schule.ch', 'client_id' => 'nicht-uuid', 'client_secret' => 's'],
            ['provider' => 'microsoft', 'tenant_id' => 'schule.ch', 'client_id' => self::CLIENT_ID],
            ['provider' => 'google', 'service_account' => '{"type":"service_account"}'],
            ['provider' => 'fax'],
        ] as $input) {
            try {
                MailConnections::create($input + ['name' => 'x', 'from_address' => 'a@schule.ch', 'port' => 25, 'encryption' => 'none']);
                $this->fail('Ungültig: '.json_encode($input));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_environment_locks_administration(): void
    {
        config(['eduksx.mail.environment' => true]);
        try {
            $this->smtp();
            $this->fail('Gesperrt erwartet.');
        } catch (ProblemException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertTrue(MailConnections::overview()['locked']);
    }

    public function test_testmail_marks_verified_applies_default_signature_and_logs_connection(): void
    {
        $c = $this->logConnection(['reply_to' => 'sekretariat@schule.ch', 'signature' => "Sekretariat\nTel. 044 000 00 00"]);
        $this->assertFalse(MailConnections::configured());

        /** @var list<Email> $sent */
        $sent = [];
        Event::listen(function (MessageSent $e) use (&$sent): void {
            $original = $e->sent->getOriginalMessage();
            if ($original instanceof Email) {
                $sent[] = $original;
            }
        });
        $verified = MailConnections::test($c->id, 'lehrer@schule.ch');

        $this->assertNotNull($verified->verified_at);
        $this->assertSame($c->mailer(), config('mail.default'));
        $this->assertSame('noreply@schule.ch', config('mail.from.address'));
        $this->assertSame('Demo', config('mail.from.name'));
        $this->assertCount(1, $sent);
        $this->assertSame('sekretariat@schule.ch', $sent[0]->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString("-- \nSekretariat\nTel. 044 000 00 00", (string) $sent[0]->getTextBody());
        $this->assertStringContainsString('Sekretariat<br>', (string) $sent[0]->getHtmlBody());
        $this->assertStringContainsString('«Protokoll»', (string) $sent[0]->getHtmlBody());
        $this->assertSame('Protokoll', DB::table('mail_log')->value('mailer'));

        // «log» sendet nicht: Versand gilt nicht als eingerichtet
        $this->assertFalse(MailConnections::configured());
    }

    public function test_testmail_works_for_inactive_connection_without_activating_it(): void
    {
        $this->logConnection();
        $inactive = $this->logConnection(['name' => 'Zweite', 'from_address' => 'zweite@schule.ch']);
        MailConnections::setActive($inactive->id, false);

        $verified = MailConnections::test($inactive->id, 'lehrer@schule.ch');

        $this->assertNotNull($verified->verified_at);
        $this->assertFalse($verified->fresh()?->is_active);
        $this->assertNull(config('mail.mailers.'.$inactive->mailer()), 'Mailer nur für die Testmail');
        $this->assertSame('Zweite', DB::table('mail_log')->value('mailer'));
    }

    public function test_default_connection_is_used_by_normal_mails(): void
    {
        $c = $this->logConnection(['signature' => 'Gruss']);
        $this->assertSame('array', config('mail.default'), 'ungeprüft noch nicht Standard (#117)');
        MailConnections::test($c->id, 'lehrer@schule.ch');
        $sent = [];
        Event::listen(function (MessageSent $e) use (&$sent): void {
            $sent[] = $e->sent->toString();
        });
        Mail::raw('Hallo', fn ($m) => $m->to('x@schule.ch')->subject('Hinweis'));

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('From: Demo <noreply@schule.ch>', $sent[0]);
        $this->assertStringContainsString('Gruss', $sent[0]);
        $this->assertSame($c->mailer(), config('mail.default'));
    }

    public function test_html_signature_is_sanitized_and_has_text_version(): void
    {
        $html = '<p onclick="x()">Freundliche Grüsse<br><b>Sekretariat</b></p><script>alert(1)</script>'
            .'<img src="https://tracker.example/p.gif"><a href="javascript:alert(1)">böse</a> <a href="https://schule.ch" style="color:red">Web</a>';
        $clean = Signature::sanitize($html);

        $this->assertStringNotContainsString('script', $clean);
        $this->assertStringNotContainsString('img', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('javascript', $clean);
        $this->assertStringNotContainsString('style', $clean);
        $this->assertStringContainsString('<a href="https://schule.ch">Web</a>', $clean);
        $this->assertStringContainsString('<b>Sekretariat</b>', $clean);
        $this->assertSame("Freundliche Grüsse\nSekretariat\nböse Web (https://schule.ch)", Signature::toText($clean));

        $c = $this->logConnection(['signature' => $html, 'signature_format' => 'html']);
        $this->assertStringNotContainsString('script', (string) $c->signature);
    }

    public function test_microsoft_graph_sends_mime_with_oauth_token(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(null, 202),
        ]);
        $c = MailConnections::create([
            'name' => 'Microsoft 365', 'provider' => 'microsoft', 'tenant_id' => 'schule.onmicrosoft.com',
            'client_id' => self::CLIENT_ID, 'client_secret' => 'ms-secret', 'from_address' => 'noreply@schule.ch',
            'signature' => 'Schule',
        ]);
        $this->assertSame(['client_secret'], $c->secretsSet());
        $this->assertNull($c->host);
        Mail::mailer($c->mailer())->to('a@schule.ch')->bcc('geheim@schule.ch')->send(new TestMail('Microsoft 365'));
        Mail::mailer($c->mailer())->to('b@schule.ch')->send(new TestMail('Microsoft 365'));

        $token = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'login.microsoftonline.com'))->values();
        $this->assertCount(1, $token);   // Token zwischengespeichert
        $this->assertSame('https://login.microsoftonline.com/schule.onmicrosoft.com/oauth2/v2.0/token', $token[0][0]->url());
        $this->assertSame('client_credentials', $token[0][0]['grant_type']);
        $this->assertSame('ms-secret', $token[0][0]['client_secret']);

        $send = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'graph.microsoft.com'))->values();
        $this->assertCount(2, $send);
        $this->assertSame('https://graph.microsoft.com/v1.0/users/noreply%40schule.ch/sendMail', $send[0][0]->url());
        $this->assertSame('Bearer tok-1', $send[0][0]->header('Authorization')[0]);
        $mime = (string) base64_decode($send[0][0]->body(), true);
        $this->assertStringStartsWith('Bcc: geheim@schule.ch', $mime);
        $this->assertStringContainsString('Subject: Testmail', $mime);
        $this->assertStringContainsString('Schule', $mime);
    }

    public function test_failed_testmail_returns_only_error_kind(): void
    {
        Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client', 'error_description' => 'AADSTS7000215 secret abc'], 401)]);
        $c = MailConnections::create([
            'name' => 'Microsoft 365', 'provider' => 'microsoft', 'tenant_id' => 'schule.onmicrosoft.com',
            'client_id' => self::CLIENT_ID, 'client_secret' => 'falsch', 'from_address' => 'noreply@schule.ch',
        ]);

        $this->postJson("/admin/mail-connections/{$c->id}/test", ['to' => 'a@schule.ch'])
            ->assertStatus(422)
            ->assertJsonPath('detail', 'Die Testmail ging nicht durch. Die Anmeldung beim Dienst wurde abgelehnt. Bitte Mandant, Client-ID und Client-Secret prüfen.')
            ->assertJsonMissing(['AADSTS7000215']);
        $this->assertNull(MailConnections::find($c->id)->verified_at);
    }

    public function test_google_gmail_api_with_service_account(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'g-tok', 'expires_in' => 3600]),
            'gmail.googleapis.com/*' => Http::response(['id' => '1']),
        ]);
        $json = $this->serviceAccount();
        $c = MailConnections::create(['name' => 'Google', 'provider' => 'google', 'service_account' => $json, 'from_address' => 'info@schule.ch']);
        $this->assertSame('versand@projekt.iam.gserviceaccount.com', $c->client_id);
        $this->assertSame(['private_key'], $c->secretsSet());
        $this->assertStringNotContainsString('PRIVATE KEY', (string) json_encode($c->toPublicArray()));

        // ändern ohne neuen Schlüssel: bisheriger bleibt
        $c = MailConnections::update($c->id, ['name' => 'Google Workspace'] + $c->toPublicArray());
        $this->assertSame(['private_key'], $c->secretsSet());
        $this->assertSame('versand@projekt.iam.gserviceaccount.com', $c->client_id);

        MailConnections::test($c->id, 'a@schule.ch');

        $token = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'oauth2.googleapis.com'))->values()[0][0];
        [, $claims] = explode('.', (string) $token['assertion']);
        $claims = json_decode((string) base64_decode(strtr($claims, '-_', '+/'), true), true);
        $this->assertSame('info@schule.ch', $claims['sub']);
        $this->assertSame(GmailTransport::SCOPE, $claims['scope']);
        $this->assertSame('versand@projekt.iam.gserviceaccount.com', $claims['iss']);

        $send = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'gmail.googleapis.com'))->values()[0][0];
        $mime = (string) base64_decode(strtr((string) $send['raw'], '-_', '+/'), true);
        $this->assertStringContainsString('To: a@schule.ch', $mime);
        $this->assertNotNull(MailConnections::find($c->id)->verified_at);
    }

    public function test_endpoints_never_return_secrets(): void
    {
        $created = $this->postJson('/admin/mail-connections', [
            'name' => 'Hostinger', 'provider' => 'smtp', 'host' => 'smtp.hostinger.com', 'port' => 465, 'encryption' => 'tls',
            'username' => 'a@schule.ch', 'password' => 'pw-geheim', 'from_address' => 'a@schule.ch',
        ])->assertCreated()->assertJsonPath('secrets_set', ['password'])->json();
        $this->assertIsArray($created);

        $index = $this->getJson('/admin/mail-connections')->assertOk()
            ->assertJsonPath('connections.0.name', 'Hostinger')
            ->assertJsonPath('presets.Infomaniak.host', 'mail.infomaniak.com');
        $this->assertStringNotContainsString('pw-geheim', (string) $index->getContent());

        $this->putJson('/admin/mail-connections/'.$created['id'], ['name' => 'Neu'] + $created)->assertOk()->assertJsonPath('name', 'Neu');
        $this->postJson('/admin/mail-connections', ['provider' => 'smtp'])->assertStatus(422);
        $second = $this->postJson('/admin/mail-connections', ['name' => 'Log', 'provider' => 'log', 'from_address' => 'b@schule.ch'])->json('id');
        $this->postJson("/admin/mail-connections/{$second}/active", ['active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->postJson("/admin/mail-connections/{$second}/default")->assertOk()->assertJsonPath('is_default', true)->assertJsonPath('is_active', true);
        $this->deleteJson('/admin/mail-connections/'.$second)->assertStatus(409);
        $this->deleteJson('/admin/mail-connections/'.$created['id'])->assertNoContent();
        $this->getJson('/admin/mail-connections/unbekannt')->assertStatus(405);
        $this->deleteJson('/admin/mail-connections/0190a000-0000-7000-8000-000000000000')->assertNotFound();
    }

    public function test_table_conforms_to_standard(): void
    {
        config(['eduksx.manifest.standards.db' => '1.5']);
        $this->assertSame([], TableKinds::problems('mail_connections'));
        foreach (Schema::getColumnListing('mail_connections') as $column) {
            $this->assertTrue(DataClasses::has('mail_connections', $column), $column);
        }
        $this->assertArrayHasKey('mail_connections', CoreDescriptions::TABLES);
    }
}
