<?php

namespace EduKSX\Core\Federation;

use InvalidArgumentException;

/**
 * Baustein «Federation»: Anmeldung über OIDC (docs/PLAN-OIDC-CLIENT-2026-12.md, KONZEPT-ANMELDUNG §2 und §4; #162).
 * Zusatzbereich: Vorgabe aus, das lokale Login bleibt Standard (AN1). Routen entstehen erst mit
 * `eduksx.federation.routes`; die Tabelle `identity_links` nur mit
 * `php artisan vendor:publish --tag=eduksx-federation-migrations`. Ohne Schalter ändert sich für Module nichts.
 *
 * Im Aufbau (Etappen 1 bis 5, #216 bis #220): Ablauf, Prüfung des ID-Tokens und Verknüpfung folgen.
 *
 * @experimental
 */
final class Federation
{
    /** Tabelle der Verknüpfungen Aussteller + Subjekt → Konto des Moduls. */
    public const TABLE = 'identity_links';

    /** Publish-Tag der Migration. */
    public const MIGRATIONS_TAG = 'eduksx-federation-migrations';

    /** Ist der Baustein eingeschaltet (Routen unter `eduksx.federation.prefix`)? */
    public static function enabled(): bool
    {
        return (bool) config('eduksx.federation.routes', false);
    }

    /** Präfix der Routen ohne Schrägstriche (Vorgabe `anmelden/extern`, getrennt von `eduksx.auth.login_path`). */
    public static function prefix(): string
    {
        $prefix = trim((string) config('eduksx.federation.prefix', 'anmelden/extern'), '/');

        return $prefix === '' ? 'anmelden/extern' : $prefix;
    }

    /**
     * Alle eingerichteten Anbieter; wirft, wenn einer ungültig eingerichtet ist.
     *
     * @return array<string, Provider>
     */
    public static function providers(): array
    {
        $providers = [];
        foreach ((array) config('eduksx.federation.providers', []) as $key => $config) {
            if (! is_array($config)) {
                throw new InvalidArgumentException("Anbieter «{$key}»: Einstellungen fehlen.");
            }
            /** @var array<string, mixed> $config */
            $providers[(string) $key] = Provider::fromArray((string) $key, $config);
        }

        return $providers;
    }

    /** Einen Anbieter nach Schlüssel; null, wenn er nicht eingerichtet ist. */
    public static function provider(string $key): ?Provider
    {
        $config = ((array) config('eduksx.federation.providers', []))[$key] ?? null;
        if (! is_array($config)) {
            return null;
        }

        /** @var array<string, mixed> $config */
        return Provider::fromArray($key, $config);
    }
}
