<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Mail\TestMailFailure;
use EduKSX\Core\Mail\Transport\SmtpHost;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;

/** Härtungen des E-Mail-Versands aus der Einbindung in Registry (#117). Nur erfundene Adressen. */
final class MailHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = '11111111-2222-3333-4444-555555555555';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail-connections');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.name', 'Demo');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        MailLog::flush();
        app()->forgetInstance('eduksx.mail.applied');
    }

    protected function tearDown(): void
    {
        SmtpHost::resolveUsing(null);
        parent::tearDown();
    }

    private function logConnection(string $name = 'Protokoll', string $from = 'noreply@schule.example'): string
    {
        return MailConnections::create(['name' => $name, 'provider' => 'log', 'from_address' => $from])->id;
    }

    public function test_testmail_bei_sperre_abgewiesen(): void
    {
        $id = $this->logConnection();
        config(['eduksx.mail.environment' => true]);

        try {
            MailConnections::test($id, 'lehrer@schule.example');
            $this->fail('Gesperrt erwartet.');
        } catch (ProblemException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertSame(0, DB::table('mail_log')->count());
    }

    public function test_standard_erst_nach_testmail_und_loeschen_setzt_mail_default_zurueck(): void
    {
        $id = $this->logConnection();
        $mailer = MailConnections::MAILER_PREFIX.$id;
        $this->assertSame('array', config('mail.default'), 'ungeprüft: Mailer der Umgebung');
        $this->assertNotNull(config('mail.mailers.'.$mailer), 'Mailer selbst ist da (Testmail)');

        MailConnections::test($id, 'lehrer@schule.example');
        $this->assertSame($mailer, config('mail.default'));
        $this->assertSame('noreply@schule.example', config('mail.from.address'));

        MailConnections::delete($id);
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('hello@example.com', config('mail.from.address'));
        $this->assertNull(config('mail.mailers.'.$mailer));
    }

    public function test_aenderung_nimmt_standard_bis_zur_naechsten_testmail_zurueck(): void
    {
        $id = $this->logConnection();
        MailConnections::test($id, 'lehrer@schule.example');
        MailConnections::update($id, ['name' => 'Neu', 'provider' => 'log', 'from_address' => 'neu@schule.example']);

        $this->assertSame('array', config('mail.default'));
    }

    public function test_standard_sofort_wenn_abgeschaltet(): void
    {
        config(['eduksx.mail.default_requires_test' => false]);
        $id = $this->logConnection();

        $this->assertSame(MailConnections::MAILER_PREFIX.$id, config('mail.default'));
    }

    public function test_inaktive_verbindung_verliert_ihren_mailer(): void
    {
        $this->logConnection();
        $second = $this->logConnection('Zweite', 'zweite@schule.example');
        $this->assertNotNull(config('mail.mailers.'.MailConnections::MAILER_PREFIX.$second));

        MailConnections::setActive($second, false);
        $this->assertNull(config('mail.mailers.'.MailConnections::MAILER_PREFIX.$second));
    }

    public function test_protokoll_ohne_adressen_und_zugangsdaten(): void
    {
        $id = MailConnections::create([
            'name' => 'Schule', 'provider' => 'smtp', 'host' => 'smtp.schule.example', 'port' => 587,
            'encryption' => 'starttls', 'username' => 'konto@schule.example', 'password' => 'Geheim-Wort-77',
            'from_address' => 'absender@schule.example',
        ])->id;
        MailConnections::update($id, ['name' => 'Schule', 'provider' => 'smtp', 'host' => 'smtp2.schule.example', 'port' => 587,
            'encryption' => 'starttls', 'username' => 'konto@schule.example', 'password' => 'Neues-Wort-88', 'from_address' => 'absender@schule.example']);
        $second = $this->logConnection();
        MailConnections::makeDefault($second);
        MailConnections::setActive($id, false);
        MailConnections::delete($id);

        $rows = DB::table('security_events')->orderBy('id')->get();
        $this->assertSame(
            ['mail.connection_created', 'mail.connection_updated', 'mail.connection_created', 'mail.connection_default_set', 'mail.connection_deactivated', 'mail.connection_deleted'],
            $rows->pluck('action')->all(),
        );
        $updated = json_decode((string) $rows[1]->details, true);
        $this->assertSame($id, $updated['connection_id']);
        $this->assertEqualsCanonicalizing(['host', 'credentials'], $updated['fields']);

        $all = $rows->toJson();
        foreach (['schule.example', 'Geheim-Wort-77', 'Neues-Wort-88', 'konto@'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_fehlgeschlagene_testmail_ohne_rohmeldung_im_log(): void
    {
        Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client', 'error_description' => 'AADSTS7000215 konto@schule.example'], 401)]);
        $id = MailConnections::create([
            'name' => 'Microsoft 365', 'provider' => 'microsoft', 'tenant_id' => 'schule.onmicrosoft.com',
            'client_id' => self::CLIENT_ID, 'client_secret' => 'falsch', 'from_address' => 'noreply@schule.example',
        ])->id;
        $logged = [];
        Log::listen(function ($message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });

        try {
            MailConnections::test($id, 'lehrer@schule.example');
            $this->fail('Fehler erwartet.');
        } catch (ProblemException) {
        }

        $text = implode("\n", $logged);
        $this->assertStringContainsString('Testmail fehlgeschlagen', $text);
        $this->assertStringNotContainsString('AADSTS', $text);
        $this->assertStringNotContainsString('schule.example', $text);
        $this->assertSame('mail.connection_test_failed', DB::table('security_events')->orderByDesc('id')->value('action'));
    }

    public function test_oauth_token_verschluesselt_und_beim_aendern_geleert(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::sequence()
                ->push(['access_token' => 'tok-alt', 'expires_in' => 3600])
                ->push(['access_token' => 'tok-neu', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(null, 202),
        ]);
        $input = ['name' => 'Microsoft 365', 'provider' => 'microsoft', 'tenant_id' => 'schule.onmicrosoft.com',
            'client_id' => self::CLIENT_ID, 'client_secret' => 'secret-1', 'from_address' => 'noreply@schule.example'];
        $id = MailConnections::create($input)->id;
        MailConnections::test($id, 'lehrer@schule.example');

        $cached = Cache::get('eduksx:mail-token:'.$id);
        $this->assertIsString($cached);
        $this->assertStringNotContainsString('tok-alt', $cached, 'verschlüsselt');

        MailConnections::update($id, ['from_address' => 'info@schule.example'] + $input);
        $this->assertNull(Cache::get('eduksx:mail-token:'.$id));
        MailConnections::test($id, 'lehrer@schule.example');
        $this->assertCount(2, Http::recorded(fn ($r) => str_contains($r->url(), 'login.microsoftonline.com')));

        MailConnections::makeDefault($this->logConnection());
        MailConnections::delete($id);
        $this->assertNull(Cache::get('eduksx:mail-token:'.$id));
    }

    public function test_anbieter_log_nur_in_entwicklung_und_test(): void
    {
        $id = $this->logConnection();
        $this->app['env'] = 'production';
        try {
            $this->assertFalse(MailConnections::logProviderAllowed());
            try {
                $this->logConnection('Zweite');
                $this->fail('«log» in Produktion abgelehnt erwartet.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            try {
                MailConnections::test($id, 'lehrer@schule.example');
                $this->fail('Versand über «log» in Produktion abgelehnt erwartet.');
            } catch (ProblemException $e) {
                $this->assertSame(422, $e->status);
            }
        } finally {
            // sonst fragt die Migration beim Aufräumen (PostgreSQL) nach Bestätigung für Produktion
            $this->app['env'] = 'testing';
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function addresses(): array
    {
        return [
            'öffentlich v4' => ['203.0.114.10', true],
            'öffentlich v6' => ['2a00:1450:4001:80b::2005', true],
            'loopback' => ['127.0.0.1', false],
            'privat 10/8' => ['10.1.2.3', false],
            'privat 172.16/12' => ['172.20.0.5', false],
            'privat 192.168/16' => ['192.168.1.1', false],
            'link-local' => ['169.254.169.254', false],
            'geteilt 100.64/10' => ['100.100.1.1', false],
            'unspezifiziert' => ['0.0.0.0', false],
            'v6 loopback' => ['::1', false],
            'v6 ULA' => ['fd00::1', false],
            'v6 link-local' => ['fe80::1', false],
            'v4 in v6' => ['::ffff:127.0.0.1', false],
            'v4 in v6, alte Form' => ['::7f00:1', false],
            'NAT64 auf intern' => ['64:ff9b::7f00:1', false],
            'NAT64 auf öffentlich' => ['64:ff9b::808:808', true],
            '6to4' => ['2002:7f00:1::1', false],
            'Multicast v4' => ['224.0.0.1', false],
            'Multicast v6' => ['ff0e::1', false],
            'v6 site-local' => ['fec0::1', false],
            'Dokumentation v4' => ['203.0.113.5', false],
            'Dokumentation v6' => ['3fff::1', false],
            'Messnetz 198.18/15' => ['198.18.0.1', false],
            'keine Adresse' => ['smtp.schule.example', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_interne_adressen_erkannt(string $ip, bool $public): void
    {
        $this->assertSame($public, SmtpHost::isPublic($ip));
    }

    public function test_host_pruefung_im_transport(): void
    {
        // DNS-Rebinding: Name zeigt auf eine interne Adresse
        SmtpHost::resolveUsing(fn (string $host): array => ['203.0.114.10', '10.0.0.5']);
        $this->assertThrows(fn () => SmtpHost::resolve('smtp.schule.example', 587), TransportException::class);

        SmtpHost::resolveUsing(fn (string $host): array => ['203.0.114.10']);
        $this->assertSame('203.0.114.10', SmtpHost::resolve('smtp.schule.example', 587));
        $this->assertThrows(fn () => SmtpHost::resolve('smtp.schule.example', 6379), TransportException::class);
        $this->assertThrows(fn () => SmtpHost::resolve('127.0.0.1', 25), TransportException::class);

        SmtpHost::resolveUsing(fn (string $host): array => []);
        $this->assertThrows(fn () => SmtpHost::resolve('gibt-es-nicht.example', 587), TransportException::class);

        config(['eduksx.mail.smtp_private_hosts' => true]);
        $this->assertSame('127.0.0.1', SmtpHost::resolve('127.0.0.1', 25));

        try {
            SmtpHost::resolve('10.9.8.7', 6379);
        } catch (TransportException $e) {
            $this->assertStringNotContainsString('10.9.8.7', $e->getMessage(), 'Meldung ohne Adresse');
        }
    }

    public function test_testmail_an_interne_adresse_scheitert_ohne_freigabe(): void
    {
        config(['eduksx.mail.smtp_private_hosts' => true]);
        $id = $this->smtp('127.0.0.1', 25)->id;
        config(['eduksx.mail.smtp_private_hosts' => false]);   // Freigabe später entzogen: Die Regel gilt auch beim Verbinden

        try {
            MailConnections::test($id, 'lehrer@schule.example');
            $this->fail('Interne Adresse abgelehnt erwartet.');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('Die Testmail ging nicht durch. '.TestMailFailure::Connection->text('smtp'), $e->getMessage());
        }
    }

    public function test_server_wird_beim_speichern_geprueft(): void
    {
        SmtpHost::resolveUsing(fn (string $host): array => ['intern.schule.example' => ['10.0.0.5'], 'smtp.schule.example' => ['203.0.114.10']][$host] ?? []);

        $this->assertSame(['host'], array_keys(MailConnections::serverProblems('intern.schule.example', 587)));
        $this->assertSame(['host', 'port'], array_keys(MailConnections::serverProblems('127.0.0.1', 6379)));
        $this->assertSame([], MailConnections::serverProblems('smtp.schule.example', 587));
        $this->assertSame([], MailConnections::serverProblems('noch-nicht-da.schule.example', 587), 'Name ohne Eintrag ist beim Speichern zulässig');
        try {
            $this->smtp('intern.schule.example', 587);
            $this->fail('Interne Adresse beim Speichern abgelehnt erwartet.');
        } catch (ValidationException $e) {
            $this->assertSame(['host'], array_keys($e->errors()));
            $this->assertStringNotContainsString('10.0.0.5', (string) json_encode($e->errors()));
        }
        $this->assertSame(0, DB::table('mail_connections')->count());

        config(['eduksx.mail.smtp_private_hosts' => true]);
        $this->assertTrue($this->smtp('intern.schule.example', 587)->exists, 'eigener Mailserver im Schulnetz');
    }

    public function test_nur_vollstaendige_servernamen_wenn_verlangt(): void
    {
        SmtpHost::resolveUsing(fn (string $host): array => ['203.0.114.10']);
        $this->assertSame([], MailConnections::serverProblems('203.0.114.10', 587));
        config(['eduksx.mail.smtp_names_only' => true]);
        foreach (['203.0.114.10', '127.1', '0x7f.0x1', 'mailserver', 'smtp.schule.example.', '-a.example'] as $host) {
            $this->assertArrayHasKey('host', MailConnections::serverProblems($host, 587), $host);
            $this->assertThrows(fn () => SmtpHost::resolve($host, 587), TransportException::class);
        }
        foreach (['smtp.schule.example', 'SMTP.Schule.Example', 'mail.xn--schler-3ya.example', 'mail.xn--p1ai'] as $host) {
            $this->assertSame([], MailConnections::serverProblems($host, 587), $host);
        }
    }

    private function smtp(string $host, int $port): MailConnection
    {
        return MailConnections::create(['name' => 'Server', 'provider' => 'smtp', 'host' => $host, 'port' => $port, 'encryption' => 'none', 'from_address' => 'noreply@schule.example']);
    }

    public function test_port_ausserhalb_der_liste_wird_abgelehnt(): void
    {
        $this->expectException(ValidationException::class);
        MailConnections::create([
            'name' => 'Redis', 'provider' => 'smtp', 'host' => 'smtp.schule.example', 'port' => 6379, 'encryption' => 'none',
            'from_address' => 'noreply@schule.example',
        ]);
    }
}
