<?php

namespace EduKSX\Core\Fetch;

use Closure;
use EduKSX\Core\Module;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Sicherer Abruf von Adressen, die jemand erfasst hat (Schutz vor SSRF; API G3, KONZEPT-CORE 4.3a; #576, #652).
 *
 *     $seite = SafeFetch::get('https://www.example.ch/kuerzel');                       // FetchedPage
 *     Http::withOptions(SafeFetch::options($adresse))->post($adresse, $meldung);      // eigener Aufruf, z. B. ein Webhook
 *
 * - Nur HTTPS auf Port 443, ohne Zugangsdaten, und nur öffentliche Adressen. Löst ein Name auch nur auf eine interne Adresse auf,
 *   wird er abgewiesen. Der Aufruf geht genau an die geprüften Adressen, damit der Name zwischen Prüfung und Aufruf nicht auf
 *   eine andere zeigen kann (DNS-Rebinding).
 * - Jede Weiterleitung wird gleich geprüft. Auf einen internen Host führt nie eine Weiterleitung von aussen.
 * - Interne Hosts nur aus `eduksx.fetch.internal_hosts` (Host oder Host:Port), also in der Hand des Betriebs; in der Entwicklung
 *   auch alle mit `eduksx.fetch.allow_internal`, im Betrieb wirkt dieser Schalter nie. Link-lokale Adressen und Metadatendienste der
 *   Cloud-Anbieter sind auch dort nie erlaubt ({@see Addresses::isForbidden()}).
 * - Grenzen für Grösse (nach dem Entpacken) und Zeit über alle Weiterleitungen. Der Inhalt bleibt im Arbeitsspeicher.
 * - Ein Proxy aus der Umgebung des Servers wird nicht benutzt: Er löste den Namen selbst auf und umginge die Prüfung. Ein Proxy aus
 *   `eduksx.fetch.proxy` erhält statt des Namens die geprüfte Adresse; interne Hosts gehen nie über ihn.
 * - Meldungen nennen weder Name noch Adresse. `get()` löst keine Ereignisse von Laravel aus (`RequestSending`, `ResponseReceived`),
 *   damit kein Diagnosewerkzeug Schlüssel oder Inhalt aufzeichnet. Darum wirkt `Http::fake()` dort nicht; Tests setzen ihren
 *   Client mit {@see clientUsing()}.
 *
 * @experimental
 */
final class SafeFetch
{
    public const MAX_BYTES = 5_000_000;

    public const MAX_SECONDS = 60;

    private const REDIRECTS = 3;

    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    private static ?Client $client = null;

    /** HTTP-Client für Tests, z. B. mit dem `MockHandler` von Guzzle; gilt auch für `Ai\ModelCall`. null = der echte. */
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
     * @throws FetchRefused
     */
    public static function get(#[\SensitiveParameter] string $url, string $accept = 'text/html, text/plain, application/json', int $maxBytes = 2_000_000, int $seconds = 15): FetchedPage
    {
        $maxBytes = max(1, min($maxBytes, self::MAX_BYTES));
        $end = microtime(true) + max(1, min($seconds, self::MAX_SECONDS));
        $internal = self::isListed($url) || self::isOpen();
        for ($step = 0; ; $step++) {
            $left = $end - microtime(true);
            if ($left <= 0) {
                throw new FetchRefused(FetchRefused::UNREACHABLE);
            }
            $response = self::request('get', $url, ['Accept' => $accept], null, $maxBytes, $left, $internal);
            $location = $response->header('Location');
            if (! in_array($response->status(), [301, 302, 303, 307, 308], true) || $location === '') {
                return new FetchedPage($url, $response->status(), $response->header('Content-Type'), $response->body());
            }
            try {
                $next = (string) UriResolver::resolve(new Uri($url), new Uri($location))->withFragment('');
            } catch (Throwable) {
                throw new FetchRefused(FetchRefused::REDIRECT);
            }
            // intern bleibt der Weg nur zu einem Host der Liste oder, in der Entwicklung, beim gleichen Host
            $inside = self::isListed($next) || (self::isOpen() && self::parts($next) === self::parts($url));
            if ($step >= self::REDIRECTS || ($inside && ! $internal)) {
                throw new FetchRefused(FetchRefused::REDIRECT);
            }
            $url = $next;
            $internal = $inside;   // wer einmal draussen war, kommt nicht mehr hinein
        }
    }

    /**
     * Ein geprüfter Aufruf ohne Weiterleitung und mit begrenzter Antwort.
     *
     * @internal für `Ai\ModelCall`
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public static function send(string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?array $json, int $maxBytes, float $seconds): Response
    {
        return self::request($method, $url, $headers, $json, $maxBytes, $seconds, self::isListed($url) || self::isOpen());
    }

    /**
     * Adresse prüfen; Optionen für den HTTP-Client von Laravel bzw. Guzzle. Ohne diese Optionen gilt die Prüfung nicht. Sie gelten für
     * genau diese Adresse und folgen keiner Weiterleitung; Zeitgrenzen setzt der Aufruf.
     *
     * @return array<string, mixed>
     *
     * @throws FetchRefused wenn der Server die Adresse nicht aufrufen darf
     */
    public static function options(#[\SensitiveParameter] string $url): array
    {
        return self::checked($url, self::isListed($url) || self::isOpen());
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    private static function request(string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?array $json, int $maxBytes, float $seconds, bool $internal): Response
    {
        $options = self::checked($url, $internal);
        $sink = new DroppingStream(Utils::streamFor(''), $maxBytes);
        try {
            $response = new Response(self::client()->request(strtoupper($method), $url, [
                ...$options, ...($json === null ? [] : ['json' => $json]), 'headers' => $headers, 'sink' => $sink, 'http_errors' => false,
                'connect_timeout' => max(0.1, min(10, $seconds)), 'timeout' => max(0.1, $seconds),
            ]));
        } catch (Throwable) {
            // ohne die Ausnahme: Sie nennt die Adresse und kann Teile der Anfrage enthalten
            throw new FetchRefused((int) $sink->getSize() >= $maxBytes ? FetchRefused::TOO_LARGE : FetchRefused::UNREACHABLE);
        }
        if (strlen($response->body()) > $maxBytes) {
            throw new FetchRefused(FetchRefused::TOO_LARGE);
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private static function checked(#[\SensitiveParameter] string $url, bool $internal): array
    {
        if (! extension_loaded('curl')) {
            throw new FetchRefused(FetchRefused::SETUP);   // nur cURL hält die geprüfte Adresse fest
        }
        [$scheme, $host, $port] = self::parts($url) ?? throw new FetchRefused(FetchRefused::INVALID);
        if (! $internal && ($scheme !== 'https' || $port !== 443)) {
            throw new FetchRefused(FetchRefused::INVALID);
        }
        $addresses = Addresses::of($host, self::$resolver);
        if ($addresses === []) {
            throw new FetchRefused(FetchRefused::UNKNOWN);
        }
        $public = array_all($addresses, Addresses::isPublic(...));
        if (array_any($addresses, Addresses::isForbidden(...)) || (! $internal && ! $public)) {
            throw new FetchRefused(FetchRefused::INTERNAL);
        }
        $targets = array_map(fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses);
        $pin = filter_var($host, FILTER_VALIDATE_IP) === false ? [CURLOPT_RESOLVE => [$host.':'.$port.':'.implode(',', $targets)]] : [];   // eine IP-Adresse ist schon fest
        $proxy = $public && $scheme === 'https' ? self::proxy() : '';

        return [
            'allow_redirects' => false,
            'proxy' => $proxy,
            'protocols' => [$scheme],
            'curl' => $proxy === ''
                ? $pin
                : [CURLOPT_CONNECT_TO => ['::'.$targets[0].':'.$port]],   // der Proxy erhält die geprüfte Adresse, TLS prüft weiterhin den Namen
        ];
    }

    private static function proxy(): string
    {
        $proxy = config('eduksx.fetch.proxy');
        if (! is_string($proxy) || trim($proxy) === '') {
            return '';
        }

        // nur diese Arten bauen einen Tunnel zur geprüften Adresse
        return preg_match('#^https?://[^\s/]+/?$#i', trim($proxy)) === 1 ? trim($proxy) : throw new FetchRefused(FetchRefused::SETUP);
    }

    /** In der Entwicklung dürfen alle internen Ziele erreichbar sein, im Betrieb nie. */
    private static function isOpen(): bool
    {
        return config('eduksx.fetch.allow_internal') === true && ! Module::isProduction();
    }

    /** Steht der Host in `eduksx.fetch.internal_hosts`? */
    private static function isListed(#[\SensitiveParameter] string $url): bool
    {
        $parts = self::parts($url);
        $allowed = array_map(fn (mixed $host): string => is_string($host) ? strtolower(trim($host)) : '', (array) config('eduksx.fetch.internal_hosts', []));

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
        // Was mit einer Zahl endet, liest cURL als IPv4-Adresse («0x7f.1», «2130706433»), auch wenn der Auflöser einen Namen darin sieht
        if (preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/', $host) === 1 && filter_var($host, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return [$scheme, $host, $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
    }
}
