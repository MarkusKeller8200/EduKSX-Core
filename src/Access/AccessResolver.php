<?php

namespace EduKSX\Core\Access;

/**
 * Einheitliche Prüfung nach dem neuen Rollenmodell (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung»,
 * Etappe 2a, #148): entscheidet aus Manifest (Schema 2), den Einträgen des Claims und der Zugriffsfrage, ob ein
 * vollständiger Weg zulässig ist. Reine Auswertung ohne Datenbank; den Anschluss an Claim und Sperrstand macht
 * {@see AccessCheck}.
 *
 * Reihenfolge: Manifest gültig → Recht bekannt → Kontext (je Kontext ein eigener Claim, R45) → Schutzklasse → Akteur → veralteter Stand → Step-up, danach
 * je Zugriffsweg (ein Eintrag des Claims): Modulrolle enthält das Recht → vererbbar (R27, je Recht) → delegierbar
 * (E38) → Befristung → zulässige Typen der Geltungsbereiche → alle Geltungsbereiche der Zuweisung treffen das Objekt
 * (R17, R21). Wege weiten einander nie aus: Jeder wird für sich geprüft. Im Zweifel wird verweigert (R34).
 *
 * `scopes()` liefert dieselben Wege für die Einschränkung von Abfragen: Ein Objekt ist genau dann sichtbar, wenn es
 * in allen Geltungsbereichen mindestens eines Wegs liegt – deckungsgleich mit `decide()`.
 *
 * Module rufen diese Klasse nicht direkt auf: Sie kennt weder Sperrstand noch Protokollpflicht. Der Weg für Module
 * ist {@see AccessCheck} oder das Gate ({@see AccessGates}).
 *
 * @experimental
 */
final class AccessResolver
{
    /**
     * @param  array<array-key, mixed>  $manifest  Inhalt von `eduksx.access` (Schema 2)
     * @param  list<ClaimEntry>  $entries  Geltende, nicht gesperrte Einträge des Claims ({@see AccessState::allowed()})
     * @param  string  $actor  Art des Akteurs aus dem Token ({@see RoleClaim::$actor})
     * @param  bool  $stale  Sperrstand veraltet ({@see AccessState::isStale()})
     * @param  bool  $stepUp  Zweiter Faktor frisch bestätigt ({@see RoleClaim::hasFreshSecondFactor()})
     */
    public static function decide(array $manifest, array $entries, AccessRequest $request, string $actor, bool $stale, bool $stepUp): AccessDecision
    {
        $ability = self::ability($manifest, $request->ability, 'organization', $actor, $stale, $stepUp);
        if (is_string($ability)) {
            return new AccessDecision(false, $ability, $request->ability);
        }
        $paths = [];
        $rejected = [];
        foreach (self::candidates($manifest, $entries, $request->ability) as $entry) {
            $reason = self::pathProblem($ability, $entry) ?? self::scopeProblem($entry, $request);
            if ($reason !== null) {
                $rejected[] = ['assignment' => $entry->assignment, 'role' => $entry->role, 'reason' => $reason];

                continue;
            }
            $paths[] = [
                'assignment' => $entry->assignment, 'role' => $entry->role, 'source_role' => $entry->sourceRole,
                'inherited' => $entry->inherited, 'delegated' => $entry->delegated, 'scopes' => $entry->scopes,
            ];
        }

        return new AccessDecision($paths !== [], $paths !== [] ? AccessDecision::ALLOWED : AccessDecision::NO_PATH, $request->ability, $paths, $rejected);
    }

    /**
     * Prüfung im Plattformkontext (R45, E61): eigener Claim, keine Organisation, keine Geltungsbereiche. Ein Weg ist
     * ein Eintrag des Claims `eduksx_platform`, dessen Modulrolle das Recht enthält. Rechte einer Organisation werden
     * hier nie erlaubt; ein veralteter Sperrstand der Plattform verweigert alles (E62). Jedes Recht der Plattform verlangt
     * Step-up; Personen bestätigen mit dem zweiten Faktor, Servicekonten sind davon ausgenommen (E65).
     *
     * @param  array<array-key, mixed>  $manifest  Inhalt von `eduksx.access` (Schema 2)
     * @param  list<PlatformEntry>  $entries  Geltende, nicht gesperrte Einträge ({@see AccessState::allowedPlatform()})
     */
    public static function decidePlatform(array $manifest, array $entries, string $ability, string $actor, bool $stale, bool $stepUp): AccessDecision
    {
        $definition = self::ability($manifest, $ability, 'platform', $actor, $stale, $stepUp);
        if (is_string($definition)) {
            return new AccessDecision(false, $definition, $ability);
        }
        /** @var array<string, list<string>> $roles */
        $roles = $manifest['roles'] ?? [];
        $paths = [];
        foreach ($entries as $entry) {
            if (in_array($ability, $roles[$entry->role] ?? [], true)) {
                $paths[] = ['assignment' => $entry->assignment, 'role' => $entry->role, 'source_role' => '', 'inherited' => false, 'delegated' => false, 'scopes' => []];
            }
        }

        return new AccessDecision($paths !== [], $paths !== [] ? AccessDecision::ALLOWED : AccessDecision::NO_PATH, $ability, $paths);
    }

    /**
     * Geltungsbereiche je zulässigem Weg, für die Einschränkung von Abfragen: Liste von «Typ → ID», innerhalb eines
     * Wegs gelten alle zugleich, zwischen den Wegen genügt einer. Leer = nichts sichtbar. Ein Weg nur mit
     * `organization` steht für die ganze Organisation.
     *
     * `$types` nennt die Typen, die das Modul in seine Abfrage übersetzt. Ein Weg mit einem anderen Typ entfällt
     * ganz: Sonst liesse das Modul eine Einschränkung weg und zeigte mehr als die Einzelprüfung erlaubt (R21, R34).
     * `organization` muss nicht genannt werden.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries
     * @param  list<string>  $types
     * @return list<array<string, string>>
     */
    public static function scopes(array $manifest, array $entries, AccessRequest $request, array $types, string $actor, bool $stale, bool $stepUp): array
    {
        return self::scopePaths($manifest, $entries, $request, $types, $actor, $stale, $stepUp)['scopes'];
    }

    /**
     * Wie `scopes()`, dazu die Zuweisungen der zulässigen Wege (für das Protokoll, E33).
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries
     * @param  list<string>  $types
     * @return array{scopes: list<array<string, string>>, assignments: list<string>}
     */
    public static function scopePaths(array $manifest, array $entries, AccessRequest $request, array $types, string $actor, bool $stale, bool $stepUp): array
    {
        $ability = self::ability($manifest, $request->ability, 'organization', $actor, $stale, $stepUp);
        if (is_string($ability)) {
            return ['scopes' => [], 'assignments' => []];
        }
        $scopes = [];
        $assignments = [];
        foreach (self::candidates($manifest, $entries, $request->ability) as $entry) {
            $organization = $entry->scopes['organization'] ?? null;
            if (self::pathProblem($ability, $entry) !== null || ($organization !== null && strtolower($organization) !== strtolower($request->organizationId))
                || array_diff(array_keys($entry->scopes), $types, ['organization']) !== []) {
                continue;
            }
            $sorted = $entry->scopes;
            ksort($sorted);
            $scopes[json_encode($sorted, JSON_THROW_ON_ERROR)] ??= $entry->scopes;
            $assignments[$entry->assignment] = true;
        }

        return ['scopes' => array_values($scopes), 'assignments' => array_map(strval(...), array_keys($assignments))];
    }

    /**
     * Eigenschaften des Rechts, wenn die Prüfungen vor den Wegen bestehen; sonst der Grund der Verweigerung.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, mixed>|string
     */
    private static function ability(array $manifest, string $name, string $context, string $actor, bool $stale, bool $stepUp): array|string
    {
        if (AccessManifest::problems($manifest) !== []) {
            return AccessDecision::MANIFEST_INVALID;
        }
        /** @var array{mode: string, abilities: array<string, array<string, mixed>>} $manifest */
        $ability = $manifest['abilities'][$name] ?? null;
        if ($ability === null) {
            return AccessDecision::UNKNOWN_ABILITY;
        }
        if (AccessManifest::context($manifest, $name) !== $context) {
            return $context === 'organization' ? AccessDecision::PLATFORM : AccessDecision::ORGANIZATION;
        }
        if ($ability['protection'] === 'system') {
            return AccessDecision::SYSTEM;
        }
        if (! in_array($actor, (array) $ability['actors'], true)) {
            return AccessDecision::ACTOR;
        }
        // im Plattformkontext verweigert ein veralteter Stand alles (E62)
        if ($stale && ($context === 'platform' || $ability['protection'] !== 'normal' || $ability['sensitive'] === true)) {
            return AccessDecision::STALE;
        }
        // Servicekonten haben keinen zweiten Faktor: Im Plattformkontext sind sie vom Step-up ausgenommen (E65)
        if ($ability['step_up'] === true && ! $stepUp && ! ($context === 'platform' && $actor === RoleClaim::SERVICE)) {
            return AccessDecision::STEP_UP;
        }

        return $ability;
    }

    /**
     * Einträge, deren Modulrolle das Recht enthält.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries
     * @return list<ClaimEntry>
     */
    private static function candidates(array $manifest, array $entries, string $ability): array
    {
        /** @var array<string, list<string>> $roles */
        $roles = $manifest['roles'] ?? [];

        return array_values(array_filter($entries, fn (ClaimEntry $entry): bool => in_array($ability, $roles[$entry->role] ?? [], true)));
    }

    /**
     * Grund, warum dieser Weg unabhängig vom Objekt nicht gilt; null, wenn er gilt.
     *
     * @param  array<string, mixed>  $ability
     */
    private static function pathProblem(array $ability, ClaimEntry $entry): ?string
    {
        if ($entry->inherited && $ability['inheritable'] !== true) {
            return AccessDecision::NOT_INHERITABLE;
        }
        if ($entry->delegated && $ability['delegable'] !== true) {
            return AccessDecision::NOT_DELEGABLE;
        }
        if ($ability['expiry_required'] === true && $entry->validUntil === null) {
            return AccessDecision::EXPIRY_REQUIRED;
        }
        if ($entry->scopes === [] || array_diff(array_keys($entry->scopes), (array) $ability['scope_types']) !== []) {
            return AccessDecision::SCOPE_TYPE;
        }

        return null;
    }

    /** Grund, warum das Objekt nicht in allen Geltungsbereichen der Zuweisung liegt; null, wenn es darin liegt. */
    private static function scopeProblem(ClaimEntry $entry, AccessRequest $request): ?string
    {
        foreach ($entry->scopes as $type => $id) {
            if ($type === 'organization') {
                if (strtolower($id) !== strtolower($request->organizationId)) {
                    return AccessDecision::OUT_OF_SCOPE;
                }

                continue;
            }
            if (! array_key_exists($type, $request->scopes)) {
                return AccessDecision::SCOPE_UNRESOLVED;
            }
            if (! in_array($id, $request->scopes[$type], true)) {
                return AccessDecision::OUT_OF_SCOPE;
            }
        }

        return null;
    }
}
