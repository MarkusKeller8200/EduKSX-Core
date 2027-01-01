<?php

namespace EduKSX\Core\Ai;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Sicherer Abruf fremder Adressen (Schutz vor SSRF; KONZEPT-CORE 4.3a, API G3; Core #576).
 *
 *     $seite = SafeFetch::get('https://www.example.ch/kuerzel');   // FetchedPage
 *     $optionen = SafeFetch::options($adresse);                    // für einen eigenen Aufruf, z. B. ein Gateway
 *
 * - Ausserhalb der eigenen Umgebung nur HTTPS auf Port 443 und nur öffentliche Adressen. Löst ein Name auch nur auf eine
 *   interne Adresse auf, wird er abgewiesen. Die geprüften Adressen werden für den Aufruf festgehalten, damit der Name
 *   zwischen Prüfung und Aufruf nicht auf eine andere zeigen kann (DNS-Rebinding).
 * - Jede Weiterleitung wird gleich geprüft. Auf einen internen Host führt nie eine Weiterleitung von aussen.
 * - Interne Hosts nur aus `eduksx.ai.internal_hosts` (Host oder Host:Port), also in der Hand des Betriebs. Link-lokale Adressen,
 *   Metadatendienste der Cloud-Anbieter und übersetzte IPv4-Adressen sind auch dort nie erlaubt.
 * - Grenzen für Grösse (nach dem Entpacken) und Zeit über alle Weiterleitungen. Der Inhalt bleibt im Arbeitsspeicher.
 * - Ein Proxy aus der Umgebung des Servers wird nicht benutzt: Er löste den Namen selbst auf und umginge die Prüfung.
 * - Meldungen nennen weder Name noch Adresse. Der Aufruf löst keine Ereignisse von Laravel aus (`RequestSending`,
 *   `ResponseReceived`), damit kein Diagnosewerkzeug Prompt, Schlüssel oder Inhalt aufzeichnet. Darum wirkt `Http::fake()` hier
 *   nicht; Tests setzen ihren Client mit {@see clientUsing()}.
 *
 * @experimental
 */
final class SafeFetch
{
    public const MAX_BYTES = 5_000_000;

    public const MAX_SECONDS = 60;

    private const REDIRECTS = 3;

    /** Nie erlaubt, auch nicht für interne Hosts: link-lokal, Metadaten, NAT64, IPv4 in IPv6, 6to4, Teredo. */
    private const NEVER = ['169.254.0.0/16', '0.0.0.0/8', '168.63.129.16/32', '100.100.100.200/32', 'fe80::/10', 'fd00:ec2::/32', '64:ff9b::/32', '::ffff:0:0/96', '::/96', '2002::/16', '2001::/32'];

    /** Zusätzlich zu den Filtern von PHP nicht öffentlich: Gruppenadressen und Dokumentation. */
    private const NOT_PUBLIC = ['224.0.0.0/3', '100.64.0.0/10', '192.0.0.0/24', '192.88.99.0/24', '198.18.0.0/15', '2001:db8::/32', '3fff::/20'];

    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    private static ?Client $client = null;

    /** HTTP-Client für Tests, z. B. mit dem `MockHandler` von Guzzle; gilt auch für {@see ModelCall}. null = der echte. */
    public static function clientUsing(?Client $client): void
    {
        self::$client = $client;
    }

    /** @internal */
    public static function client(): Client
    {
        return self::$client ?? new Client;
    }

    /** @param  (Closure(string): list<string>)|null  $resolver  Auflöser für Tests: Name → Adressen */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * Seite abrufen. Der Status ist der letzte ohne Weiterleitung, auch 404 oder 500.
     *
     * @throws AiException ADDRESS, TOO_LARGE oder UNREACHABLE
     */
    public static function get(#[\SensitiveParameter] string $url, string $accept = 'text/html, text/plain, application/json', int $maxBytes = 2_000_000, int $seconds = 15): FetchedPage
    {
        $maxBytes = max(1, min($maxBytes, self::MAX_BYTES));
        $end = microtime(true) + max(1, min($seconds, self::MAX_SECONDS));
        $internal = self::internal($url);
        for ($step = 0; ; $step++) {
            $left = $end - microtime(true);
            if ($left <= 0) {
                throw new AiException(AiException::UNREACHABLE);
            }
            $response = self::send('get', $url, ['Accept' => $accept], null, $maxBytes, $left);
            $location = $response->header('Location');
            if (! in_array($response->status(), [301, 302, 303, 307, 308], true) || $location === '') {
                return new FetchedPage($url, $response->status(), $response->header('Content-Type'), $response->body());
            }
            try {
                $next = (string) UriResolver::resolve(new Uri($url), new Uri($location))->withFragment('');
            } catch (Throwable) {
                throw new AiException(AiException::ADDRESS);
            }
            if ($step >= self::REDIRECTS || (self::internal($next) && ! $internal)) {
                throw new AiException(AiException::ADDRESS);
            }
            $url = $next;
            $internal = self::internal($next);   // wer einmal draussen war, kommt nicht mehr hinein
        }
    }

    /**
     * Ein geprüfter Aufruf ohne Weiterleitung und mit begrenzter Antwort.
     *
     * @internal für {@see ModelCall}
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public static function send(string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?array $json, int $maxBytes, float $seconds): Response
    {
        $sink = new DroppingStream(Utils::streamFor(''), $maxBytes);
        try {
            $response = new Response(self::client()->request(strtoupper($method), $url, [
                ...self::options($url), ...($json === null ? [] : ['json' => $json]), 'headers' => $headers, 'sink' => $sink, 'http_errors' => false,
                'connect_timeout' => max(0.1, min(10, $seconds)), 'timeout' => max(0.1, $seconds),
            ]));
        } catch (AiException $e) {
            throw $e;
        } catch (Throwable) {
            // ohne die Ausnahme: Sie nennt die Adresse und kann Teile der Anfrage enthalten
            throw new AiException((int) $sink->getSize() >= $maxBytes ? AiException::TOO_LARGE : AiException::UNREACHABLE);
        }
        if (strlen($response->body()) > $maxBytes) {
            throw new AiException(AiException::TOO_LARGE);
        }

        return $response;
    }

    /**
     * Adresse prüfen; Optionen für den HTTP-Client von Laravel bzw. Guzzle. Ohne diese Optionen gilt die Prüfung nicht.
     *
     * @return array<string, mixed>
     *
     * @throws AiException wenn der Server die Adresse nicht aufrufen darf
     */
    public static function options(#[\SensitiveParameter] string $url): array
    {
        if (! extension_loaded('curl')) {
            throw new AiException(AiException::ADDRESS);   // nur cURL hält die geprüfte Adresse fest
        }
        [$scheme, $host, $port] = self::parts($url) ?? throw new AiException(AiException::ADDRESS);
        $internal = self::internal($url);
        if (! $internal && ($scheme !== 'https' || $port !== 443)) {
            throw new AiException(AiException::ADDRESS);
        }
        $addresses = self::lookup($host);
        if ($addresses === []) {
            throw new AiException(AiException::UNREACHABLE);
        }
        foreach ($addresses as $address) {
            if (self::within($address, self::NEVER) || (! $internal && ! self::isPublic($address))) {
                throw new AiException(AiException::ADDRESS);
            }
        }

        return [
            'allow_redirects' => false,
            'proxy' => '',
            'protocols' => [$scheme],
            'curl' => [
                CURLOPT_RESOLVE => [$host.':'.$port.':'.implode(',', array_map(fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses))],
            ],
        ];
    }

    /** Öffentliche Adresse: weder privat, lokal, reserviert, link-lokal noch eine übersetzte IPv4-Adresse. */
    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! self::within($ip, self::NEVER) && ! self::within($ip, self::NOT_PUBLIC)
            && (! str_contains($ip, ':') || self::within($ip, ['2000::/3']));
    }

    /** Steht der Host in `eduksx.ai.internal_hosts`? */
    private static function internal(#[\SensitiveParameter] string $url): bool
    {
        $parts = self::parts($url);
        $allowed = array_map(fn (mixed $host): string => is_string($host) ? strtolower(trim($host)) : '', (array) config('eduksx.ai.internal_hosts', []));

        return $parts !== null && (in_array($parts[1], $allowed, true) || in_array($parts[1].':'.$parts[2], $allowed, true));
    }

    /** @return array{string, string, int}|null Schema, Host ohne Klammern, Port */
    private static function parts(#[\SensitiveParameter] string $url): ?array
    {
        // Zeichen, die PHP und cURL verschieden lesen, gibt es in einer gültigen Adresse nicht
        $parts = strlen($url) > 2000 || preg_match('/[^\x21-\x7e]|[\\\\"<>^`{|}]/', $url) === 1 ? false : parse_url($url);
        $scheme = strtolower(is_array($parts) ? ($parts['scheme'] ?? '') : '');
        $host = trim(strtolower(is_array($parts) ? ($parts['host'] ?? '') : ''), '[]');
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || ! in_array($scheme, ['http', 'https'], true)
            || (preg_match('/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/', $host) !== 1 && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)) {
            return null;
        }

        return [$scheme, $host, $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
    }

    /** @param  list<string>  $ranges  Bereiche als Adresse/Länge */
    private static function within(string $ip, array $ranges): bool
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false) {
            return true;   // nicht lesbar: wie gesperrt
        }
        foreach ($ranges as $range) {
            [$net, $length] = explode('/', $range);
            $base = (string) inet_pton($net);
            if (strlen($base) !== strlen($bytes)) {
                continue;
            }
            $full = intdiv((int) $length, 8);
            $mask = 0xFF << (8 - (int) $length % 8) & 0xFF;
            if (strncmp($bytes, $base, $full) === 0 && ($mask === 0 || (ord($bytes[$full] ?? "\0") & $mask) === (ord($base[$full] ?? "\0") & $mask))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function lookup(#[\SensitiveParameter] string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $addresses = gethostbynamel($host) ?: [];   // auch Einträge aus /etc/hosts
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }
}
