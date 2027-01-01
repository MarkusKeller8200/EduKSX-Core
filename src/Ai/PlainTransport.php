<?php

namespace EduKSX\Core\Ai;

use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Transport für das Paket von Anthropic: mit Zeitgrenze, ohne Weiterleitung und ohne Ereignisse.
 *
 * @internal für {@see ModelCall}
 */
final readonly class PlainTransport implements ClientInterface
{
    public function __construct(private Client $client, private int $seconds) {}

    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return $this->client->send($request, ['timeout' => $this->seconds, 'connect_timeout' => 10, 'allow_redirects' => false, 'http_errors' => false]);
    }
}
