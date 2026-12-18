<?php

namespace EduKSX\Core\System;

use EduKSX\Core\Module;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Hinweis auf neuere Versionen (#93, aus dem Glossary): fragt höchstens einmal täglich die öffentlichen Releases des
 * Moduls auf GitHub ab – nur die Versionsnummer; GitHub sieht dabei die Adresse des Servers und den Abruf. Misslingt
 * die Abfrage, wird nach 15 Minuten neu gefragt. Aus, solange das Modul kein Repository in
 * `eduksx.system.update_repo` nennt, und abschaltbar mit `EDUKSX_UPDATE_CHECK=false` (z. B. im Schulnetz ohne
 * Internet).
 *
 * @experimental
 */
final class UpdateCheck
{
    private const CACHE_KEY = 'eduksx.system.update_latest';

    public static function enabled(): bool
    {
        return (bool) config('eduksx.system.update_check', true) && self::repo() !== null;
    }

    /** Neueste veröffentlichte Version (ohne «v»), null wenn aus, unbekannt oder nicht erreichbar. */
    public static function latest(): ?string
    {
        $repo = self::repo();
        if ($repo === null || ! self::enabled()) {
            return null;
        }

        $key = self::CACHE_KEY.'.'.$repo;
        $cached = Cache::get($key);
        if (! is_string($cached)) {
            try {
                $response = Http::timeout(5)->acceptJson()
                    ->withHeaders(['User-Agent' => 'EduKSX-Update-Check'])
                    ->get("https://api.github.com/repos/{$repo}/releases/latest");
                $cached = $response->successful() ? ltrim((string) $response->json('tag_name', ''), 'v') : '';
            } catch (Throwable) {
                $cached = '';
            }
            Cache::put($key, $cached, $cached === '' ? 900 : 86400);
        }

        return preg_match('/^\d+\.\d+\.\d+$/', $cached) === 1 ? $cached : null;
    }

    /**
     * @return array{enabled: bool, installed: string, latest: string|null, newer: bool, kind: string|null, url: string|null}
     */
    public static function status(): array
    {
        $installed = Module::version();
        $latest = self::latest();
        $newer = $latest !== null && version_compare($latest, $installed, '>');

        return [
            'enabled' => self::enabled(),
            'installed' => $installed,
            'latest' => $latest,
            'newer' => $newer,
            'kind' => $newer ? self::kind($installed, (string) $latest) : null,
            'url' => $newer ? 'https://github.com/'.self::repo()."/releases/tag/v{$latest}" : null,
        ];
    }

    /** Art der Änderung nach Semantic Versioning: major, minor oder patch. */
    public static function kind(string $from, string $to): string
    {
        [$a1, $a2] = array_map('intval', explode('.', $from) + [0, 0, 0]);
        [$b1, $b2] = array_map('intval', explode('.', $to) + [0, 0, 0]);
        if ($b1 !== $a1) {
            return 'major';
        }

        return $b2 !== $a2 ? 'minor' : 'patch';
    }

    public static function forget(): void
    {
        $repo = self::repo();
        if ($repo !== null) {
            Cache::forget(self::CACHE_KEY.'.'.$repo);
        }
    }

    /** `owner/name` aus der Konfiguration, sonst null. */
    private static function repo(): ?string
    {
        $repo = config('eduksx.system.update_repo');

        return is_string($repo) && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) === 1 ? $repo : null;
    }
}
