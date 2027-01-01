<?php

namespace EduKSX\Core\Ai;

use EduKSX\Core\Fetch\SafeFetch;

/**
 * Ein KI-Anbieter, wie ihn das Modul einrichtet (Core #576). Ohne die Angaben nach EduKSX-Architektur KONZEPT-KI-WERKZEUGE
 * KW17 entsteht kein Anbieter, und ohne Anbieter gibt es keinen Aufruf:
 *
 *     Provider::from('claude', ['kind' => Provider::CLAUDE, 'contract' => 'Vertrag 2027-03', 'data_location' => 'USA',
 *         'training_excluded' => true, 'retention' => '30 Tage']);
 *     Provider::from('mistral', ['kind' => Provider::COMPATIBLE, 'base_url' => 'https://api.mistral.ai/v1', …]);
 *
 * Welche Anbieter ein Modul zulässt und ob die Angaben stimmen, entscheidet und prüft das Modul. Der Schlüssel gehört nicht
 * hierher: Das Modul übergibt ihn bei jedem Aufruf, der Core speichert ihn nie.
 *
 * @experimental
 */
final readonly class Provider
{
    /** Claude von Anthropic über das Paket `anthropic-ai/sdk` (Composer `suggest`); die Adresse ist fest. */
    public const CLAUDE = 'claude';

    /** Dienst mit der Schnittstelle von OpenAI (`/chat/completions`), auch im eigenen Netz ({@see SafeFetch}). */
    public const COMPATIBLE = 'openai_compatible';

    /** Zulässige Felder in `extra`. Alles andere könnte Werkzeuge, Speicherung oder fremde Ersatzmodelle einschalten (KW11 b, KW17). */
    public const EXTRA = ['temperature', 'top_p', 'seed', 'random_seed', 'reasoning_effort', 'response_format', 'safe_prompt'];

    /** @param  array<string, mixed>  $extra */
    private function __construct(
        public string $name,
        public string $kind,
        public string $baseUrl,
        public string $contract,
        public string $dataLocation,
        public string $retention,
        public string $tokensField,
        public array $extra,
    ) {}

    /**
     * @param  string  $name  Kurzname für das Protokoll, z. B. `mistral`
     * @param  array<string, mixed>  $config  `kind`, `contract`, `data_location`, `training_excluded` (true), `retention`; bei
     *                                        {@see COMPATIBLE} dazu `base_url` und freiwillig `tokens_field` (Vorgabe `max_tokens`) und `extra` (weitere Felder der Anfrage, nur aus {@see EXTRA})
     *
     * @throws AiException PROVIDER_INCOMPLETE, sobald eine Angabe fehlt
     */
    public static function from(string $name, array $config): self
    {
        $text = fn (string $key): string => is_string($config[$key] ?? null) ? trim($config[$key]) : '';
        $kind = $text('kind');
        $url = $kind === self::CLAUDE ? 'https://api.anthropic.com' : rtrim($text('base_url'), '/');
        $tokens = $text('tokens_field') !== '' ? $text('tokens_field') : 'max_tokens';
        $extra = $config['extra'] ?? [];
        if (preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $name) !== 1 || ! in_array($kind, [self::CLAUDE, self::COMPATIBLE], true) || $url === ''
            || $text('contract') === '' || $text('data_location') === '' || $text('retention') === '' || ($config['training_excluded'] ?? null) !== true
            || ! in_array($tokens, ['max_tokens', 'max_completion_tokens'], true)
            || ! is_array($extra) || array_diff(array_keys($extra), self::EXTRA) !== []) {
            throw new AiException(AiException::PROVIDER_INCOMPLETE);
        }

        return new self($name, $kind, $url, $text('contract'), $text('data_location'), $text('retention'), $tokens, $extra);
    }
}
