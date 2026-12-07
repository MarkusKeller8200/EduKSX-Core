<?php

namespace EduKSX\Core\Tests\Extern\Mail;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/**
 * Suite «extern» (#99, nur Nachtlauf und vor dem Release): je eine echte Testmail über Microsoft 365 (Graph) und
 * Google Workspace (Gmail-API) an ein Testpostfach, danach Rücklesen aus dem Postfach. Zugangsdaten nur aus der
 * GitHub-Umgebung «test-extern» (Markus trägt sie ein); ohne sie wird übersprungen. Nur Testkonten, keine
 * Personendaten.
 *
 * Microsoft (App-Registrierung im Testmandanten): Mail.Send für das Absenderpostfach, Mail.Read für das
 * Empfangspostfach. EDUKSX_EXTERN_MS_TENANT, _MS_CLIENT_ID, _MS_CLIENT_SECRET, _MS_FROM, _MS_TO.
 * Google (Dienstkonto mit domänenweiter Delegation): gmail.send und gmail.readonly.
 * EDUKSX_EXTERN_GOOGLE_SERVICE_ACCOUNT (JSON), _GOOGLE_FROM, _GOOGLE_TO.
 */
final class EchterVersandTest extends TestCase
{
    use RefreshDatabase;

    private const WAIT_SECONDS = 90;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail-connections');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('app.name', 'EduKSX Nachtlauf '.bin2hex(random_bytes(4)));
        $app['config']->set('mail.default', 'array');
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        MailLog::flush();
        app()->forgetInstance('eduksx.mail.applied');
    }

    /** @return array<string, string> */
    private function secrets(string ...$names): array
    {
        $values = [];
        foreach ($names as $name) {
            $value = getenv('EDUKSX_EXTERN_'.$name);
            if (! is_string($value) || $value === '') {
                $this->markTestSkipped("EDUKSX_EXTERN_{$name} fehlt – Testkonto in der Umgebung «test-extern» eintragen (docs/TESTEN.md).");
            }
            $values[$name] = $value;
        }

        return $values;
    }

    private function subject(): string
    {
        return 'Testmail – '.config('app.name');
    }

    /** Wiederholt abfragen, bis die Mail im Postfach ist. */
    private function waitFor(callable $found): bool
    {
        $deadline = time() + self::WAIT_SECONDS;
        while (time() < $deadline) {
            if ($found()) {
                return true;
            }
            sleep(5);
        }

        return false;
    }

    public function test_microsoft_365_sends_and_mail_arrives(): void
    {
        $s = $this->secrets('MS_TENANT', 'MS_CLIENT_ID', 'MS_CLIENT_SECRET', 'MS_FROM', 'MS_TO');
        $c = MailConnections::create([
            'name' => 'Microsoft 365 (Test)', 'provider' => 'microsoft', 'tenant_id' => $s['MS_TENANT'],
            'client_id' => $s['MS_CLIENT_ID'], 'client_secret' => $s['MS_CLIENT_SECRET'], 'from_address' => $s['MS_FROM'],
            'signature' => 'EduKSX Nachtlauf',
        ]);

        $this->assertInstanceOf(MailConnection::class, MailConnections::test($c->id, $s['MS_TO']));

        $token = Http::asForm()->post("https://login.microsoftonline.com/{$s['MS_TENANT']}/oauth2/v2.0/token", [
            'client_id' => $s['MS_CLIENT_ID'], 'client_secret' => $s['MS_CLIENT_SECRET'],
            'scope' => 'https://graph.microsoft.com/.default', 'grant_type' => 'client_credentials',
        ])->throw()->json('access_token');
        $subject = $this->subject();
        $arrived = $this->waitFor(fn (): bool => Http::withToken((string) $token)
            ->get('https://graph.microsoft.com/v1.0/users/'.rawurlencode($s['MS_TO']).'/messages', [
                '$filter' => "subject eq '".str_replace("'", "''", $subject)."'", '$select' => 'subject,from',
            ])->throw()->json('value') !== []);

        $this->assertTrue($arrived, 'Mail nicht im Testpostfach angekommen');
    }

    public function test_google_workspace_sends_and_mail_arrives(): void
    {
        $s = $this->secrets('GOOGLE_SERVICE_ACCOUNT', 'GOOGLE_FROM', 'GOOGLE_TO');
        $c = MailConnections::create([
            'name' => 'Google Workspace (Test)', 'provider' => 'google', 'service_account' => $s['GOOGLE_SERVICE_ACCOUNT'],
            'from_address' => $s['GOOGLE_FROM'], 'signature' => 'EduKSX Nachtlauf',
        ]);

        $this->assertInstanceOf(MailConnection::class, MailConnections::test($c->id, $s['GOOGLE_TO']));

        $token = $this->googleReadToken($s['GOOGLE_SERVICE_ACCOUNT'], $s['GOOGLE_TO']);
        $subject = $this->subject();
        $arrived = $this->waitFor(fn (): bool => (int) Http::withToken($token)
            ->get('https://gmail.googleapis.com/gmail/v1/users/me/messages', ['q' => 'subject:"'.$subject.'" newer_than:1d'])
            ->throw()->json('resultSizeEstimate', 0) > 0);

        $this->assertTrue($arrived, 'Mail nicht im Testpostfach angekommen');
    }

    /** Token mit gmail.readonly für das Empfangspostfach (nur zum Rücklesen im Test). */
    private function googleReadToken(string $json, string $mailbox): string
    {
        $account = json_decode($json, true);
        $this->assertIsArray($account);
        $encode = fn (array $part): string => rtrim(strtr(base64_encode((string) json_encode($part, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $now = time();
        $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
            'iss' => $account['client_email'], 'sub' => $mailbox, 'scope' => 'https://www.googleapis.com/auth/gmail.readonly',
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 600,
        ]);
        openssl_sign($unsigned, $signature, (string) $account['private_key'], OPENSSL_ALGO_SHA256);

        return (string) Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned.'.'.rtrim(strtr(base64_encode((string) $signature), '+/', '-_'), '='),
        ])->throw()->json('access_token');
    }
}
