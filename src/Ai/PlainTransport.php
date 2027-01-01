<?php

namespace EduKSX\Core\Ai;

use EduKSX\Core\Fetch\SafeFetch;
use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Transport für das Paket von Anthropic: geprüfte Adresse wie bei {@see SafeFetch}, mit Zeitgrenze, ohne Weiterleitung und ohne Ereignisse.
 *
 * @internal für {@see ModelCall}
 */
final readonly class PlainTransport implements ClientInterface
{
    public function __construct(private Client $client, private int $seconds) {}

    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return $this->client->send($request, [...SafeFetch::options((string) $request->getUri()), 'timeout' => $this->seconds, 'connect_timeout' => 10, 'http_errors' => false]);
    }
}
