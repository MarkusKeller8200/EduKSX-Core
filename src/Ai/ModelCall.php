<?php

namespace EduKSX\Core\Ai;

use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use EduKSX\Core\Fetch\FetchRefused;
use EduKSX\Core\Fetch\SafeFetch;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use Throwable;

/**
 * Aufruf eines Sprachmodells mit festem Antwortformat (KONZEPT-CORE 4.3a, KW11 b, c, d, f, g, h; Core #576).
 *
 *     $antwort = ModelCall::ask($anbieter, $schluessel, 'claude-opus-5-6', $systemanweisung, $prompt, [
 *         'type' => 'object', 'additionalProperties' => false, 'required' => ['belegt'],
 *         'properties' => ['belegt' => ['type' => 'boolean'], 'zitat' => ['type' => 'string', 'maxLength' => 400]],
 *     ]);   // geprüfte Antwort oder AiException
 *
 * - Vor jedem Aufruf prüft {@see PersonalHints} Systemanweisung, Prompt, Schema und Zusatzfelder; ein Treffer verhindert den Aufruf. Abschalten
 *   lässt sich das nicht.
 * - Das Modell erhält nie Werkzeuge. Die Antwort muss dem Schema entsprechen, sonst wird sie verworfen, nie repariert.
 * - Je Aufruf gelten Grenzen für Länge, Antwort und Zeit; Grenzen je Lauf und Kosten setzt das Modul.
 * - Den Schlüssel übergibt das Modul je Aufruf. Protokolliert werden nur Anbieter, Grund und Status, nie Prompt, Antwort,
 *   Schlüssel oder Fehlertext des Anbieters. Es gibt keine Wiederholung und keine Weiterleitung.
 * - Lehnt ein Claude-Modell aus Sicherheitsgründen ab, darf ein anderes Modell desselben Anbieters antworten.
 *
 * Prompts, Schema, Auswahl der Daten, Moderation und Kennzeichnung bleiben im Modul (KW11 e).
 *
 * @experimental
 */
final class ModelCall
{
    /** Obergrenze der Antwort in Token, einschliesslich des Nachdenkens des Modells. */
    public const MAX_TOKENS = 16_000;

    /** Obergrenze von Systemanweisung und Prompt zusammen in Bytes. */
    public const MAX_INPUT = 200_000;

    public const MAX_SECONDS = 300;

    private const MAX_ANSWER = 1_000_000;

    /** Grenzen, die Claude im Schema nicht annimmt; geprüft werden sie hier trotzdem. */
    private const LOCAL_KEYWORDS = ['minLength', 'maxLength', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minItems', 'maxItems', 'uniqueItems', 'pattern'];

    /**
     * @param  array<string, mixed>  $schema  JSON-Schema der Antwort: ein Objekt mit `additionalProperties: false`
     * @param  int  $maxTokens  höchstens {@see MAX_TOKENS}
     * @return array<string, mixed> Antwort, die dem Schema entspricht
     *
     * @throws AiException
     */
    public static function ask(Provider $provider, #[\SensitiveParameter] string $key, string $model, #[\SensitiveParameter] string $system, #[\SensitiveParameter] string $prompt, array $schema, int $maxTokens = self::MAX_TOKENS, int $seconds = 120): array
    {
        if (($schema['type'] ?? null) !== 'object' || ($schema['additionalProperties'] ?? null) !== false) {
            throw new InvalidArgumentException('Das Schema der Antwort ist ein Objekt mit additionalProperties: false (KW11 c).');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/@-]{0,119}$/', $model) !== 1) {
            throw new AiException(AiException::MODEL);
        }
        if (strlen($system) + strlen($prompt) > self::MAX_INPUT) {
            throw new AiException(AiException::TOO_LARGE);
        }
        if (PersonalHints::in($system) || PersonalHints::in($prompt) || PersonalHints::in(json_encode([$schema, $provider->extra], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))) {
            throw new AiException(AiException::PERSONAL_DATA);
        }
        $maxTokens = max(1, min($maxTokens, self::MAX_TOKENS));
        $seconds = max(1, min($seconds, self::MAX_SECONDS));
        $text = self::guarded($provider, fn (): string => $provider->kind === Provider::CLAUDE
            ? self::claude($key, $model, $system, $prompt, $schema, $maxTokens, $seconds)
            : self::compatible($provider, $key, $model, $system, $prompt, $schema, $maxTokens, $seconds));

        return self::checked($text, $schema) ?? throw new AiException(AiException::FORMAT);
    }

    /**
     * Modelle, die der Schlüssel nutzen darf; prüft damit auch den Schlüssel.
     *
     * @return list<string>
     *
     * @throws AiException
     */
    public static function models(Provider $provider, #[\SensitiveParameter] string $key, int $seconds = 20): array
    {
        $seconds = max(1, min($seconds, self::MAX_SECONDS));
        $found = self::guarded($provider, function () use ($provider, $key, $seconds): array {
            if ($provider->kind === Provider::CLAUDE) {
                $ids = [];
                foreach (self::client($key, $seconds)->models->list(limit: 1000)->getItems() as $model) {
                    $ids[] = $model->id;
                }

                return $ids;
            }
            $data = self::success(SafeFetch::send('get', $provider->baseUrl.'/models', self::headers($key), null, self::MAX_ANSWER, $seconds))->json('data');

            return array_map(fn (mixed $model): mixed => is_array($model) ? ($model['id'] ?? null) : null, is_array($data) ? $data : []);
        });
        $ids = array_values(array_unique(array_filter($found, fn (mixed $id): bool => is_string($id) && $id !== '' && strlen($id) <= 120)));
        sort($ids, SORT_NATURAL);

        return $ids;
    }

    /** @param  array<string, mixed>  $schema */
    private static function claude(#[\SensitiveParameter] string $key, string $model, #[\SensitiveParameter] string $system, #[\SensitiveParameter] string $prompt, array $schema, int $maxTokens, int $seconds): string
    {
        $format = ['type' => 'json_schema', 'schema' => self::forClaude($schema)];
        // ältere Modelle kennen weder Aufwand noch Ersatzmodell
        $current = preg_match('/^claude-(?:fable|opus|sonnet|haiku)-5/', $model) === 1;
        $fallback = preg_match('/^claude-(?:fable-5|opus-5|sonnet-5-[56])/', $model) === 1;
        $answer = self::client($key, $seconds)->beta->messages->create(
            maxTokens: $maxTokens, model: $model, system: $system, messages: [['role' => 'user', 'content' => $prompt]],
            outputConfig: $current ? ['effort' => 'medium', 'format' => $format] : ['format' => $format],
            fallbacks: $fallback ? 'default' : null,
            betas: $fallback ? ['server-side-fallback-2026-07-01'] : null,
        );
        if ($answer->stopReason !== 'end_turn') {
            throw new AiException(match ($answer->stopReason) {
                'refusal' => AiException::REFUSED,
                'schema_enforcement_failed' => AiException::FORMAT,
                default => AiException::INCOMPLETE,
            });
        }
        $text = '';
        foreach ($answer->content as $block) {
            $text = $block instanceof BetaTextBlock ? $block->text : $text;   // das JSON steht im letzten Textblock
        }

        return $text;
    }

    private static function client(#[\SensitiveParameter] string $key, int $seconds): Client
    {
        if (! class_exists(Client::class)) {
            throw new AiException(AiException::PACKAGE_MISSING);
        }
        if ($key === '') {
            throw new AiException(AiException::KEY);   // sonst suchte das Paket einen Schlüssel in der Umgebung des Servers
        }
        $transport = new PlainTransport(SafeFetch::client(), $seconds);

        // Adresse fest, damit eine Umgebungsvariable des Servers den Schlüssel nicht umleitet
        return new Client(apiKey: $key, baseUrl: 'https://api.anthropic.com', openTelemetry: false, requestOptions: ['transporter' => $transport, 'maxRetries' => 0]);
    }

    /** @param  array<string, mixed>  $schema */
    private static function compatible(Provider $provider, #[\SensitiveParameter] string $key, string $model, #[\SensitiveParameter] string $system, #[\SensitiveParameter] string $prompt, array $schema, int $maxTokens, int $seconds): string
    {
        // nicht jeder Anbieter erzwingt ein Schema: Es steht im Auftrag, geprüft wird die Antwort immer
        $system .= "\n\nAntworte nur mit einem JSON-Objekt nach diesem Schema, ohne weiteren Text:\n".json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $response = self::success(SafeFetch::send('post', $provider->baseUrl.'/chat/completions', self::headers($key), [
            ...$provider->extra, 'model' => $model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]],
            $provider->tokensField => $maxTokens,
        ], self::MAX_ANSWER, $seconds));
        $choice = $response->json('choices.0');
        $finish = is_array($choice) ? ($choice['finish_reason'] ?? null) : null;
        if ($finish !== 'stop') {
            throw new AiException(match ($finish) {
                'content_filter' => AiException::REFUSED,
                'length' => AiException::INCOMPLETE,
                default => AiException::UNEXPECTED,
            });
        }
        $content = $choice['message']['content'] ?? '';

        // Modelle, die nachdenken, liefern bei einigen Anbietern Teile statt Text
        return is_array($content)
            ? implode('', array_map(fn (mixed $part): string => is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null) ? $part['text'] : '', $content))
            : (is_string($content) ? $content : '');
    }

    /** @return array<string, string> */
    private static function headers(#[\SensitiveParameter] string $key): array
    {
        // ein Modell im eigenen Netz kommt ohne Schlüssel aus
        return ['Accept' => 'application/json', ...($key === '' ? [] : ['Authorization' => 'Bearer '.$key])];
    }

    /** Auch eine Weiterleitung ist ein Fehler: Der Schlüssel geht nur an die eingerichtete Adresse. */
    private static function success(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }
        throw new ProviderStatus($response->status());
    }

    /**
     * Ausnahmen vereinheitlichen; protokolliert werden nur Anbieter, Grund und Status (KW11 h).
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private static function guarded(Provider $provider, callable $call): mixed
    {
        $status = null;
        try {
            return $call();
        } catch (AiException $e) {
            $error = $e;
        } catch (FetchRefused $e) {
            $error = new AiException(match ($e->reason) {
                FetchRefused::TOO_LARGE => AiException::TOO_LARGE,
                FetchRefused::UNKNOWN, FetchRefused::UNREACHABLE => AiException::UNREACHABLE,
                default => AiException::ADDRESS,
            });
        } catch (ProviderStatus $e) {
            $status = $e->status;
            $error = AiException::forStatus($status);
        } catch (APIConnectionException) {
            $error = new AiException(AiException::UNREACHABLE);
        } catch (APIStatusException $e) {
            $status = (int) $e->status;
            $error = AiException::forStatus($status);
        } catch (Throwable) {
            $error = new AiException(AiException::UNEXPECTED);
        }
        Log::warning('KI-Aufruf fehlgeschlagen', ['provider' => $provider->name, 'reason' => $error->reason, 'status' => $status]);

        throw $error;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private static function checked(#[\SensitiveParameter] string $text, array $schema): ?array
    {
        // einzige Nachsicht: das ganze Objekt in einem Codeblock
        $text = trim($text);
        if (preg_match('/\A```(?:json)?\s*(\{.*\})\s*```\z/s', $text, $m) === 1) {
            $text = $m[1];
        }
        $data = json_decode($text, false, 32);
        if (! is_object($data)) {
            return null;
        }
        try {
            $valid = (new Validator)->validate($data, Helper::toJSON($schema))->isValid();
        } catch (Throwable) {
            throw new InvalidArgumentException('Das Schema der Antwort ist ungültig.');
        }
        $answer = $valid ? json_decode($text, true, 32) : null;

        return is_array($answer) ? $answer : null;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private static function forClaude(array $schema): array
    {
        $schema = array_diff_key($schema, array_flip(self::LOCAL_KEYWORDS));
        foreach (['properties', '$defs', 'definitions'] as $named) {   // hier sind die Schlüssel Namen, keine Regeln
            if (is_array($schema[$named] ?? null)) {
                $schema[$named] = array_map(fn (mixed $part): mixed => is_array($part) ? self::forClaude($part) : $part, $schema[$named]);
            }
        }
        foreach (['items', 'anyOf', 'allOf'] as $nested) {
            if (is_array($schema[$nested] ?? null)) {
                $schema[$nested] = array_is_list($schema[$nested])
                    ? array_map(fn (mixed $part): mixed => is_array($part) ? self::forClaude($part) : $part, $schema[$nested]) : self::forClaude($schema[$nested]);
            }
        }

        return $schema;
    }
}
