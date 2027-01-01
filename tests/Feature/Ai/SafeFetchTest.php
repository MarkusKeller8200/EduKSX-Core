<?php

namespace EduKSX\Core\Tests\Feature\Ai;

use EduKSX\Core\Ai\AiException;
use EduKSX\Core\Ai\SafeFetch;
use EduKSX\Core\Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/** Sicherer Abruf (#576, Architektur KONZEPT-CORE 4.3a, API G3). */
final class SafeFetchTest extends TestCase
{
    use FakesHttp;

    private const PUBLIC = '93.184.216.34';

    /** @var array<string, list<string>> */
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dns = ['quelle.example' => [self::PUBLIC], 'zweite.example' => ['2606:2800:220:1::1'], 'intern.example' => ['10.0.0.5'],
            'gemischt.example' => [self::PUBLIC, '192.168.1.1'], 'modell.intern' => ['10.0.0.5'], 'meta.intern' => ['169.254.169.254']];
        SafeFetch::resolveUsing(fn (string $host): array => $this->dns[$host] ?? []);
    }

    protected function tearDown(): void
    {
        SafeFetch::resolveUsing(null);
        SafeFetch::clientUsing(null);
        parent::tearDown();
    }

    private function refused(string $reason, callable $call): void
    {
        try {
            $call();
        } catch (AiException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('example', $e->getMessage());

            return;
        }
        $this->fail('Nicht abgewiesen');
    }

    public function test_oeffentliche_seite_wird_geladen_und_die_gepruefte_adresse_festgehalten(): void
    {
        $this->fakeHttp(['https://quelle.example/seite' => new Response(200, ['Content-Type' => 'text/html'], 'Text')]);

        $page = SafeFetch::get('https://quelle.example/seite');

        $this->assertSame(['https://quelle.example/seite', 200, 'text/html', 'Text'], [$page->url, $page->status, $page->contentType, $page->body]);
        $options = SafeFetch::options('https://quelle.example/seite');
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);
        $this->assertSame(['quelle.example:443:'.self::PUBLIC], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(['zweite.example:443:[2606:2800:220:1::1]'], SafeFetch::options('https://zweite.example')['curl'][CURLOPT_RESOLVE]);
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        $no = AiException::ADDRESS;

        return [
            'ohne TLS' => ['http://quelle.example/', $no],
            'anderer Port' => ['https://quelle.example:8443/', $no],
            'anderes Schema' => ['file:///etc/passwd', $no],
            'gopher' => ['gopher://quelle.example/', $no],
            'mit Zugangsdaten' => ['https://quelle.example@intern.example/', $no],
            'Rückstrich' => ['https://quelle.example\\@intern.example/', $no],
            'Zeilenumbruch' => ["https://quelle.example/\r\nX: y", $no],
            'Name auf private Adresse' => ['https://intern.example/', $no],
            'eine von zwei Adressen privat' => ['https://gemischt.example/', $no],
            'Loopback' => ['https://127.0.0.1/', $no],
            'Loopback IPv6' => ['https://[::1]/', $no],
            'Metadaten' => ['https://169.254.169.254/latest', $no],
            'IPv4 in IPv6' => ['https://[::ffff:10.0.0.5]/', $no],
            'NAT64' => ['https://[64:ff9b::a00:5]/', $no],
            '6to4' => ['https://[2002:a00:5::1]/', $no],
            'ULA' => ['https://[fd00::1]/', $no],
            'CGNAT' => ['https://100.64.0.1/', $no],
            'Gruppenadresse' => ['https://224.0.0.1/', $no],
            'unbekannter Name' => ['https://fehlt.example/', AiException::UNREACHABLE],
        ];
    }

    #[DataProvider('addresses')]
    public function test_interne_und_ungueltige_adressen_werden_ohne_aufruf_abgewiesen(string $url, string $reason): void
    {
        $this->fakeHttp();
        $this->refused($reason, fn () => SafeFetch::get($url));
        $this->assertSame([], $this->sent);
    }

    public function test_dezimale_und_oktale_schreibweise_umgeht_die_pruefung_nicht(): void
    {
        SafeFetch::resolveUsing(null);   // der echte Auflöser übersetzt «2130706433» in 127.0.0.1
        foreach (['https://2130706433/', 'https://0177.0.0.1/', 'https://127.1/', 'https://localhost/'] as $url) {
            try {
                SafeFetch::options($url);
                $this->fail($url);
            } catch (AiException $e) {
                $this->assertContains($e->reason, [AiException::ADDRESS, AiException::UNREACHABLE]);
            }
        }
    }

    public function test_weiterleitung_wird_wie_die_erste_adresse_geprueft(): void
    {
        $this->fakeHttp([
            'https://quelle.example/ok' => new Response(302, ['Location' => 'https://zweite.example/ziel#teil']),
            'https://zweite.example/ziel' => new Response(301, ['Location' => '/ende']),
            'https://zweite.example/ende' => new Response(body: 'Ende'),
            'https://quelle.example/intern' => new Response(302, ['Location' => 'https://intern.example/']),
            'https://quelle.example/meta' => new Response(302, ['Location' => 'http://169.254.169.254/latest']),
            'https://quelle.example/erlaubt' => new Response(307, ['Location' => 'http://modell.intern/']),
            'https://quelle.example/kreis' => new Response(302, ['Location' => '/kreis']),
            'http://modell.intern/start' => new Response(302, ['Location' => 'https://quelle.example/erlaubt']),
            'http://modell.intern/hin' => new Response(302, ['Location' => '/her']),
            'http://modell.intern/her' => new Response(body: 'intern'),
            '*' => new Response(body: 'darf nie geladen werden'),
        ]);
        config(['eduksx.ai.internal_hosts' => ['modell.intern']]);

        $page = SafeFetch::get('https://quelle.example/ok');
        $this->assertSame(['https://zweite.example/ende', 'Ende'], [$page->url, $page->body]);
        foreach (['intern', 'meta', 'erlaubt', 'kreis'] as $path) {
            $this->refused(AiException::ADDRESS, fn () => SafeFetch::get('https://quelle.example/'.$path));
        }
        $this->refused(AiException::ADDRESS, fn () => SafeFetch::get('http://modell.intern/start'));   // intern, hinaus und wieder hinein
        $this->assertSame('intern', SafeFetch::get('http://modell.intern/hin')->body);
        $urls = array_map(fn ($request): string => (string) $request->getUri(), $this->sent);
        $this->assertSame([], array_values(array_filter($urls, fn (string $url): bool => str_contains($url, 'intern.') || str_contains($url, '169.254') || $url === 'http://modell.intern/')));
    }

    public function test_interne_hosts_nur_aus_der_liste_und_nie_metadaten(): void
    {
        $this->refused(AiException::ADDRESS, fn () => SafeFetch::options('http://modell.intern:11434/v1'));
        config(['eduksx.ai.internal_hosts' => ['Modell.intern:11434', 'meta.intern']]);

        $this->assertSame(['modell.intern:11434:10.0.0.5'], SafeFetch::options('http://modell.intern:11434/v1')['curl'][CURLOPT_RESOLVE]);
        $this->refused(AiException::ADDRESS, fn () => SafeFetch::options('http://modell.intern:22/'));
        $this->refused(AiException::ADDRESS, fn () => SafeFetch::options('http://meta.intern/'));
    }

    public function test_zu_grosser_inhalt_wird_verworfen(): void
    {
        $this->fakeHttp(['*' => new Response(body: str_repeat('a', 101))]);
        $this->refused(AiException::TOO_LARGE, fn () => SafeFetch::get('https://quelle.example/', maxBytes: 100));
        $this->assertSame(101, strlen(SafeFetch::get('https://quelle.example/', maxBytes: 101)->body));
    }

    /** Ohne Attrappe: Die festgehaltene Adresse und die Grenzen wirken im echten HTTP-Client. */
    public function test_grenzen_und_festgehaltene_adresse_gegen_einen_echten_server(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $router = tempnam(sys_get_temp_dir(), 'ai');
        file_put_contents($router, '<?php if ($_SERVER["REQUEST_URI"] === "/langsam") { sleep(3); } elseif ($_SERVER["REQUEST_URI"] === "/gross") { '
            .'if (function_exists("gzencode")) { header("Content-Encoding: gzip"); echo gzencode(str_repeat("a", 3000000)); } } else { echo "Host ".$_SERVER["HTTP_HOST"]; }');
        $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
                usleep(50_000);
            }
            $this->dns['echt.intern'] = ['127.0.0.1'];   // diesen Namen kennt nur der Auflöser des Tests
            config(['eduksx.ai.internal_hosts' => ['echt.intern']]);
            $url = "http://echt.intern:{$port}";

            $this->assertSame("Host echt.intern:{$port}", SafeFetch::get($url.'/')->body);
            $this->refused(AiException::TOO_LARGE, fn () => SafeFetch::get($url.'/gross', maxBytes: 100_000));
            $this->refused(AiException::UNREACHABLE, fn () => SafeFetch::get($url.'/langsam', seconds: 1));
        } finally {
            proc_terminate($process);
            proc_close($process);
            unlink($router);
        }
    }
}
