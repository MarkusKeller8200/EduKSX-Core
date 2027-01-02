<?php

namespace EduKSX\Core\Tests\Integration\Mail;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\TestMail;
use EduKSX\Core\Mail\TestMailFailure;
use EduKSX\Core\Mail\Transport\GmailTransport;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Microsoft Graph und Gmail-API über echtes HTTP gegen die WireMock-Attrappe (#91, #92, #99): Token, MIME, erneuter
 * Versuch nach abgelaufenem Token, Ablehnung durch den Anbieter (429, 403), falsche Zugangsdaten.
 */
final class OAuthProviderTest extends MailIntegrationTestCase
{
    private const CLIENT_ID = '11111111-2222-3333-4444-555555555555';

    private const TENANT = 'schule.onmicrosoft.com';

    private const GRAPH_SEND = '/graph/v1.0/users/noreply%40schule.ch/sendMail';

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireService('WireMock', self::wiremock());
        $this->resetWiremock();
        config()->set('eduksx.mail.endpoints', [
            'microsoft_login' => self::wiremock().'/ms-login',
            'microsoft_graph' => self::wiremock().'/graph',
            'google_token' => self::wiremock().'/google/token',
            'gmail' => self::wiremock().'/gmail',
        ]);
    }

    private function microsoft(string $secret = 'ms-secret'): MailConnection
    {
        return MailConnections::create([
            'name' => 'Microsoft 365', 'provider' => 'microsoft', 'tenant_id' => self::TENANT,
            'client_id' => self::CLIENT_ID, 'client_secret' => $secret, 'from_address' => 'noreply@schule.ch',
            'signature' => 'Schule Beispiel',
        ]);
    }

    private function microsoftToken(int $status = 200, string $token = 'tok-1'): void
    {
        $this->stub(
            ['method' => 'POST', 'urlPath' => '/ms-login/'.self::TENANT.'/oauth2/v2.0/token'],
            $status === 200
                ? ['status' => 200, 'jsonBody' => ['access_token' => $token, 'expires_in' => 3600, 'token_type' => 'Bearer']]
                : ['status' => $status, 'jsonBody' => ['error' => 'invalid_client', 'error_description' => 'AADSTS7000215: Invalid client secret ms-falsch']],
        );
    }

    /** @param  array<string, mixed>  $request */
    private static function formValue(array $request, string $key): ?string
    {
        parse_str((string) $request['body'], $form);
        $value = $form[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @param  array<string, mixed>  $request */
    private static function header(array $request, string $name): ?string
    {
        foreach ((array) $request['headers'] as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return is_array($value) ? (string) $value[0] : (string) $value;
            }
        }

        return null;
    }

    public function test_graph_sends_mime_with_client_credentials(): void
    {
        $this->microsoftToken();
        $this->stub(['method' => 'POST', 'url' => self::GRAPH_SEND], ['status' => 202]);
        $c = $this->microsoft();

        MailConnections::test($c->id, 'empfang@schule.ch');
        Mail::mailer($c->mailer())->to('a@schule.ch')->bcc('verdeckt@schule.ch')->send(new TestMail('Microsoft 365'));

        $token = $this->recorded('POST', '/ms-login/'.self::TENANT.'/oauth2/v2.0/token');
        $this->assertCount(1, $token, 'Token wird zwischengespeichert');
        $this->assertSame('client_credentials', self::formValue($token[0], 'grant_type'));
        $this->assertSame(self::CLIENT_ID, self::formValue($token[0], 'client_id'));
        $this->assertSame('ms-secret', self::formValue($token[0], 'client_secret'));
        $this->assertSame('https://graph.microsoft.com/.default', self::formValue($token[0], 'scope'));

        $sent = $this->recorded('POST', '/graph/v1.0/users/noreply%40schule.ch/sendMail');
        $this->assertCount(2, $sent);
        $mimes = [];
        foreach ($sent as $request) {
            $this->assertSame('Bearer tok-1', self::header($request, 'Authorization'));
            $this->assertStringStartsWith('text/plain', (string) self::header($request, 'Content-Type'));
            $mimes[] = (string) base64_decode((string) $request['body'], true);
        }
        $all = implode("\n", $mimes);
        $this->assertStringContainsString('To: empfang@schule.ch', $all);
        $this->assertStringContainsString('Bcc: verdeckt@schule.ch', $all);
        $this->assertStringContainsString('Schule Beispiel', $all);
        $this->assertNotNull(MailConnections::find($c->id)->verified_at);
    }

    public function test_graph_renews_expired_token_once(): void
    {
        $this->stub(['method' => 'POST', 'urlPath' => '/ms-login/'.self::TENANT.'/oauth2/v2.0/token'],
            ['status' => 200, 'jsonBody' => ['access_token' => 'tok-alt', 'expires_in' => 3600]],
            ['scenarioName' => 'token', 'requiredScenarioState' => 'Started', 'newScenarioState' => 'erneuert']);
        $this->stub(['method' => 'POST', 'urlPath' => '/ms-login/'.self::TENANT.'/oauth2/v2.0/token'],
            ['status' => 200, 'jsonBody' => ['access_token' => 'tok-neu', 'expires_in' => 3600]],
            ['scenarioName' => 'token', 'requiredScenarioState' => 'erneuert']);
        $this->stub(['method' => 'POST', 'url' => self::GRAPH_SEND, 'headers' => ['Authorization' => ['equalTo' => 'Bearer tok-alt']]],
            ['status' => 401, 'jsonBody' => ['error' => ['code' => 'InvalidAuthenticationToken']]]);
        $this->stub(['method' => 'POST', 'url' => self::GRAPH_SEND, 'headers' => ['Authorization' => ['equalTo' => 'Bearer tok-neu']]],
            ['status' => 202]);
        $c = $this->microsoft();

        MailConnections::test($c->id, 'empfang@schule.ch');

        $this->assertCount(2, $this->recorded('POST', '/ms-login/'.self::TENANT.'/oauth2/v2.0/token'));
        $this->assertCount(2, $this->recorded('POST', '/graph/v1.0/users/noreply%40schule.ch/sendMail'));
        $this->assertNotNull(MailConnections::find($c->id)->verified_at);
    }

    public function test_graph_sends_as_signed_in_account(): void
    {
        $this->microsoftToken();
        $this->stub(['method' => 'POST', 'urlPath' => '/graph/v1.0/me/sendMail'], ['status' => 202]);
        $c = MailConnections::create(['name' => 'Microsoft 365', 'provider' => 'microsoft', 'auth_method' => 'account', 'tenant_id' => self::TENANT,
            'client_id' => self::CLIENT_ID, 'client_secret' => 'ms-secret', 'from_address' => 'noreply@schule.ch']);
        MailConnections::connectAccount($c, self::TENANT, 'erneuern-1');

        MailConnections::test($c->id, 'empfang@schule.ch');

        $token = $this->recorded('POST', '/ms-login/'.self::TENANT.'/oauth2/v2.0/token');
        $this->assertSame('refresh_token', self::formValue($token[0], 'grant_type'));
        $this->assertSame('erneuern-1', self::formValue($token[0], 'refresh_token'));
        $sent = $this->recorded('POST', '/graph/v1.0/me/sendMail');
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('From: Demo <noreply@schule.ch>', (string) base64_decode((string) $sent[0]['body'], true));
    }

    /** @return array<string, array{int, string, TestMailFailure}> */
    public static function rejections(): array
    {
        return [
            'Abruflimit' => [429, 'ApplicationThrottled', TestMailFailure::Connection],
            'keine Berechtigung' => [403, 'ErrorAccessDenied', TestMailFailure::Address],
            'Störung' => [503, 'ServiceNotAvailable', TestMailFailure::Connection],
        ];
    }

    #[DataProvider('rejections')]
    public function test_graph_rejection_is_reported_without_details(int $status, string $code, TestMailFailure $reason): void
    {
        $this->microsoftToken();
        $this->stub(['method' => 'POST', 'url' => self::GRAPH_SEND],
            ['status' => $status, 'headers' => ['Retry-After' => '30'], 'jsonBody' => ['error' => ['code' => $code, 'message' => 'Mailbox noreply@schule.ch']]]);
        $c = $this->microsoft();

        try {
            MailConnections::test($c->id, 'empfang@schule.ch');
            $this->fail('Ablehnung muss gemeldet werden.');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame(['to' => [$reason->text('microsoft')]], $e->errors);   // nie die Meldung des Dienstes (#598)
        }
        $this->assertNull(MailConnections::find($c->id)->verified_at);
    }

    public function test_graph_wrong_secret_fails_without_leaking(): void
    {
        $this->microsoftToken(401);
        $c = $this->microsoft('ms-falsch');

        try {
            MailConnections::test($c->id, 'empfang@schule.ch');
            $this->fail('Falsches Secret muss scheitern.');
        } catch (ProblemException $e) {
            $this->assertSame(['to' => [TestMailFailure::SignIn->text('microsoft')]], $e->errors);
            $this->assertStringNotContainsString('ms-falsch', (string) json_encode($e->errors).$e->getMessage());
            $this->assertStringNotContainsString('AADSTS', (string) json_encode($e->errors).$e->getMessage());
        }
        $this->assertCount(0, $this->recorded('POST', '/graph/v1.0/users/noreply%40schule.ch/sendMail'));
    }

    public function test_gmail_signs_jwt_for_sender_mailbox(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $public = openssl_pkey_get_details($key)['key'] ?? '';
        $this->stub(['method' => 'POST', 'urlPath' => '/google/token'], ['status' => 200, 'jsonBody' => ['access_token' => 'g-tok', 'expires_in' => 3600]]);
        $this->stub(['method' => 'POST', 'urlPath' => '/gmail/gmail/v1/users/me/messages/send'], ['status' => 200, 'jsonBody' => ['id' => '18c0', 'labelIds' => ['SENT']]]);
        $c = MailConnections::create([
            'name' => 'Google Workspace', 'provider' => 'google', 'from_address' => 'info@schule.ch', 'reply_to' => 'sekretariat@schule.ch',
            'service_account' => (string) json_encode(['type' => 'service_account', 'client_email' => 'versand@projekt.iam.gserviceaccount.com', 'private_key' => $pem]),
        ]);

        MailConnections::test($c->id, 'empfang@schule.ch');

        $token = $this->recorded('POST', '/google/token');
        $this->assertCount(1, $token);
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', self::formValue($token[0], 'grant_type'));
        [$header, $claims, $signature] = explode('.', (string) self::formValue($token[0], 'assertion'));
        $decode = fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true);
        $this->assertSame(1, openssl_verify($header.'.'.$claims, $decode($signature), $public, OPENSSL_ALGO_SHA256), 'JWT mit dem Schlüssel des Dienstkontos signiert');
        $claims = json_decode($decode($claims), true);
        $this->assertSame('info@schule.ch', $claims['sub']);
        $this->assertSame(GmailTransport::SCOPE, $claims['scope']);
        $this->assertSame(GmailTransport::TOKEN_URL, $claims['aud']);

        $sent = $this->recorded('POST', '/gmail/gmail/v1/users/me/messages/send');
        $this->assertCount(1, $sent);
        $this->assertSame('Bearer g-tok', self::header($sent[0], 'Authorization'));
        $body = json_decode((string) $sent[0]['body'], true);
        $mime = $decode((string) $body['raw']);
        $this->assertStringContainsString('To: empfang@schule.ch', $mime);
        $this->assertStringContainsString('Reply-To: sekretariat@schule.ch', $mime);
        $this->assertNotNull(MailConnections::find($c->id)->verified_at);
    }
}
