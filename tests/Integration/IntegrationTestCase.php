<?php

namespace EduKSX\Core\Tests\Integration;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Grundlage der Suite «integration» (#99): echte Protokolle gegen die Dienste aus compose.test.yaml (Mailpit,
 * WireMock). Fehlt ein Dienst, wird der Test lokal übersprungen; in der CI (CI oder EDUKSX_TEST_DIENSTE gesetzt)
 * schlägt er fehl, damit nichts unbemerkt wegfällt. Adressen über EDUKSX_TEST_* (Vorgaben für localhost).
 */
abstract class IntegrationTestCase extends TestCase
{
    protected static function setting(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected static function smtpHost(): string
    {
        return self::setting('EDUKSX_TEST_SMTP_HOST', '127.0.0.1');
    }

    protected static function smtpPort(): int
    {
        return (int) self::setting('EDUKSX_TEST_SMTP_PORT', '1025');
    }

    protected static function smtpsHost(): string
    {
        return self::setting('EDUKSX_TEST_SMTPS_HOST', '127.0.0.1');
    }

    protected static function smtpsPort(): int
    {
        return (int) self::setting('EDUKSX_TEST_SMTPS_PORT', '1465');
    }

    protected static function mailpitApi(bool $tls = false): string
    {
        return $tls ? self::setting('EDUKSX_TEST_MAILPIT_TLS_API', 'http://127.0.0.1:8026') : self::setting('EDUKSX_TEST_MAILPIT_API', 'http://127.0.0.1:8025');
    }

    protected static function wiremock(): string
    {
        return self::setting('EDUKSX_TEST_WIREMOCK', 'http://127.0.0.1:8080');
    }

    protected static function caFile(): string
    {
        return self::setting('EDUKSX_TEST_TLS_CA', dirname(__DIR__, 2).'/build/test-tls/ca.crt');
    }

    /** Dienst erreichbar? Sonst lokal überspringen, in der CI scheitern. */
    protected function requireService(string $name, string $url): void
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? 80);
        $socket = @fsockopen($host, $port, $errno, $error, 2.0);
        if ($socket !== false) {
            fclose($socket);

            return;
        }
        $message = "Dienst {$name} ({$host}:{$port}) nicht erreichbar – composer dienste:start (docs/TESTEN.md).";
        if (getenv('CI') !== false && getenv('CI') !== '' || getenv('EDUKSX_TEST_DIENSTE') !== false && getenv('EDUKSX_TEST_DIENSTE') !== '') {
            $this->fail($message);
        }
        $this->markTestSkipped($message);
    }

    protected function mailpit(bool $tls = false): PendingRequest
    {
        return Http::baseUrl(self::mailpitApi($tls))->acceptJson()->timeout(10);
    }

    /** Alle Mails in Mailpit löschen. */
    protected function clearMailpit(bool $tls = false): void
    {
        $this->mailpit($tls)->delete('/api/v1/messages')->throw();
    }

    /**
     * Neueste Mail an eine Adresse, mit Kopf und Inhalt (Mailpit-API).
     *
     * @return array<string, mixed>
     */
    protected function receivedMail(string $to, bool $tls = false): array
    {
        $list = $this->mailpit($tls)->get('/api/v1/search', ['query' => 'to:"'.$to.'"'])->throw()->json('messages');
        $this->assertIsArray($list);
        $this->assertNotEmpty($list, "Keine Mail an {$to} in Mailpit.");
        $message = $this->mailpit($tls)->get('/api/v1/message/'.$list[0]['ID'])->throw()->json();
        $this->assertIsArray($message);

        return $message;
    }

    protected function wiremockAdmin(): PendingRequest
    {
        return Http::baseUrl(self::wiremock().'/__admin')->asJson()->acceptJson()->timeout(10);
    }

    /** WireMock zurücksetzen: Antworten, Aufzeichnungen und Szenarien. */
    protected function resetWiremock(): void
    {
        $this->wiremockAdmin()->post('/reset')->throw();
    }

    /**
     * Antwort hinterlegen (WireMock-Mapping, https://wiremock.org/docs/stubbing/).
     *
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $extra
     */
    protected function stub(array $request, array $response, array $extra = []): void
    {
        $this->wiremockAdmin()->post('/mappings', ['request' => $request, 'response' => $response] + $extra)->throw();
    }

    /**
     * Aufgezeichnete Anfragen an einen Pfad.
     *
     * @return list<array<string, mixed>>
     */
    protected function recorded(string $method, string $urlPath): array
    {
        $requests = $this->wiremockAdmin()->post('/requests/find', ['method' => $method, 'urlPath' => $urlPath])->throw()->json('requests');
        $this->assertIsArray($requests);

        /** @var list<array<string, mixed>> $requests */
        return $requests;
    }
}
