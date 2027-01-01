<?php

namespace EduKSX\Core\Tests\Feature\Fetch;

use EduKSX\Core\Fetch\SafeFetch;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/** Antworten ohne Netz: je Adresse eine Liste, die letzte wiederholt sich. */
trait FakesHttp
{
    /** @var list<RequestInterface> */
    private array $sent = [];

    /** @param  array<string, Response|Throwable|list<Response|Throwable>>  $answers  Adresse oder «*» → Antworten */
    private function fakeHttp(array $answers = []): void
    {
        $this->sent = [];
        SafeFetch::clientUsing(new Client(['handler' => function (RequestInterface $request) use (&$answers): PromiseInterface {
            $this->sent[] = $request;
            $key = isset($answers[(string) $request->getUri()]) ? (string) $request->getUri() : '*';
            $answer = $answers[$key] ?? throw new RuntimeException('Unerwarteter Aufruf');
            if (is_array($answer)) {
                $answer = count($answers[$key]) > 1 ? array_shift($answers[$key]) : $answer[0];
            }

            return $answer instanceof Throwable ? Create::rejectionFor($answer) : Create::promiseFor($answer);
        }]));
    }

    /** @param  array<array-key, mixed>|string  $body */
    private static function reply(array|string $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], is_string($body) ? $body : (string) json_encode($body));
    }
}
