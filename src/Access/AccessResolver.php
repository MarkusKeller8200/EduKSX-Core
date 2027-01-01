<?php

namespace EduKSX\Core\Access;

/**
 * Einheitliche Prüfung nach dem neuen Rollenmodell (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung»,
 * Etappe 2a, #148): entscheidet aus Manifest (Schema 2), den Einträgen des Claims und der Zugriffsfrage, ob ein
 * vollständiger Weg zulässig ist. Reine Auswertung ohne Datenbank; den Anschluss an Claim und Sperrstand macht
 * {@see AccessCheck}.
 *
 * Reihenfolge: Manifest gültig → Recht bekannt → Kontext (je Kontext ein eigener Claim, R45) → Schutzklasse → Akteur → veralteter Stand → Step-up
 * → zweiter Faktor bei erhöhtem Schutz (E77 d), danach
 * je Zugriffsweg (ein Eintrag des Claims): Modulrolle enthält das Recht → vererbbar (R27, je Recht) → delegierbar
 * (E38) → Befristung → zulässige Typen der Geltungsbereiche → alle Geltungsbereiche der Zuweisung treffen das Objekt
 * (R17, R21). Wege weiten einander nie aus: Jeder wird für sich geprüft. Im Zweifel wird verweigert (R34). Ein Recht
 * mit erhöhtem Schutz (`elevated`, E77) gilt zudem nur, wenn im selben Geltungsbereich sein Grundrecht gilt
 * ({@see AccessManifest::baseOf()}, E77 h); ein delegierter Weg dafür braucht ein Ende (E77 f).
 *
 * `scopes()` liefert dieselben Wege für die Einschränkung von Abfragen: Ein Objekt ist genau dann sichtbar, wenn es
 * in allen Geltungsbereichen mindestens eines Wegs liegt – deckungsgleich mit `decide()`; bei erhöhtem Schutz
 * höchstens strenger (siehe `scopePaths()`).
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
     * @param  bool  $secondFactor  Mit zweitem Faktor angemeldet ({@see RoleClaim::$secondFactor}); Step-up schliesst es ein
     */
    public static function decide(array $manifest, array $entries, AccessRequest $request, string $actor, bool $stale, bool $stepUp, bool $secondFactor = false): AccessDecision
    {
        $ability = self::ability($manifest, $request->ability, 'organization', $actor, $stale, $stepUp, $secondFactor);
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
        $base = AccessManifest::baseOf($request->ability, (array) $manifest['abilities']);
        if ($paths !== [] && $base !== null
            && ! self::decide($manifest, $entries, new AccessRequest($base, $request->organizationId, $request->scopes), $actor, $stale, $stepUp, $secondFactor)->allowed) {
            // erhöhter Schutz wirkt nur, wo im selben Geltungsbereich das Grundrecht wirkt (E77 h)
            return new AccessDecision(false, AccessDecision::BASE_MISSING, $request->ability, [], $rejected);
        }

        return new AccessDecision($paths !== [], $paths !== [] ? AccessDecision::ALLOWED : AccessDecision::NO_PATH, $request->ability, $paths, $rejected);
    }

    /**
     * Wege für ein nach UT9 b gekennzeichnetes Recht: dieselben Geltungsbereiche wie bei jeder Zuweisung, aber ohne
     * Modulrolle. Ob der Zugang freigegeben und die Sitzung frisch bestätigt ist, prüft {@see GuestEntries}.
     *
     * @internal für {@see GuestEntries}
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries  Einträge des einen Zugangs
     */
    public static function decideGuestEntry(array $manifest, array $entries, AccessRequest $request, bool $stale): AccessDecision
    {
        if (AccessManifest::structureProblems($manifest) !== []) {
            return new AccessDecision(false, AccessDecision::MANIFEST_INVALID, $request->ability);
        }
        if (! AccessManifest::guestEntry($manifest, $request->ability)) {
            return new AccessDecision(false, AccessDecision::ACTOR, $request->ability);
        }
        if ($stale) {
            return new AccessDecision(false, AccessDecision::STALE, $request->ability);
        }
        /** @var array<string, mixed> $ability */
        $ability = $manifest['abilities'][$request->ability];
        $rejected = [];
        foreach ($entries as $entry) {
            $reason = self::pathProblem($ability, $entry) ?? self::scopeProblem($entry, $request);
            if ($reason === null) {
                return new AccessDecision(true, AccessDecision::ALLOWED, $request->ability, [[
                    'assignment' => $entry->assignment, 'role' => '', 'source_role' => $entry->sourceRole,
                    'inherited' => false, 'delegated' => false, 'scopes' => $entry->scopes,
                ]]);
            }
            $rejected[] = ['assignment' => $entry->assignment, 'role' => $entry->role, 'reason' => $reason];
        }

        return new AccessDecision(false, AccessDecision::NO_PATH, $request->ability, [], $rejected);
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
    public static function scopes(array $manifest, array $entries, AccessRequest $request, array $types, string $actor, bool $stale, bool $stepUp, bool $secondFactor = false): array
    {
        return self::scopePaths($manifest, $entries, $request, $types, $actor, $stale, $stepUp, $secondFactor)['scopes'];
    }

    /**
     * Wie `scopes()`, dazu die Zuweisungen der zulässigen Wege (für das Protokoll, E33).
     *
     * Bei erhöhtem Schutz (E77 h) ist ein Weg nur so weit sichtbar, wie zugleich ein Weg des Grundrechts reicht: Je
     * Paar aus einem Weg des Rechts und einem des Grundrechts entsteht ein Weg mit den Geltungsbereichen beider.
     * Nennen beide denselben Typ mit verschiedenen IDs, entfällt das Paar (im Zweifel weniger sichtbar, R34).
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries
     * @param  list<string>  $types
     * @return array{scopes: list<array<string, string>>, assignments: list<string>}
     */
    public static function scopePaths(array $manifest, array $entries, AccessRequest $request, array $types, string $actor, bool $stale, bool $stepUp, bool $secondFactor = false): array
    {
        $ability = self::ability($manifest, $request->ability, 'organization', $actor, $stale, $stepUp, $secondFactor);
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
        $base = AccessManifest::baseOf($request->ability, (array) $manifest['abilities']);
        if ($base !== null && $scopes !== []) {
            $basePaths = self::scopePaths($manifest, $entries, new AccessRequest($base, $request->organizationId, $request->scopes), $types, $actor, $stale, $stepUp, $secondFactor);
            $joined = [];
            foreach ($scopes as $own) {
                foreach ($basePaths['scopes'] as $other) {
                    $merged = self::merge($own, $other);
                    if ($merged !== null) {
                        ksort($merged);
                        $joined[json_encode($merged, JSON_THROW_ON_ERROR)] ??= $merged;
                    }
                }
            }
            if ($joined === []) {
                return ['scopes' => [], 'assignments' => []];
            }
            $scopes = $joined;
            // fürs Protokoll: die Zuweisungen beider Rechte, auch solche ohne passendes Paar (grob, nie zu wenig)
            $assignments += array_fill_keys($basePaths['assignments'], true);
        }

        return ['scopes' => array_values($scopes), 'assignments' => array_map(strval(...), array_keys($assignments))];
    }

    /**
     * Zuweisungen per Verweis (IA14), deren Auflösung diese Frage noch ändern kann, auch über das Grundrecht (E77 h). Für alle
     * anderen fragt der Core Ident nicht: Jeder Abruf nennt Ident die Zuweisung und wird dort protokolliert.
     *
     * @internal für {@see AccessCheck}
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries
     * @param  list<string>|null  $types  Typen einer Abfrage ({@see scopes()}); null bei der Prüfung eines Objekts
     * @return list<string>
     */
    public static function unresolved(array $manifest, array $entries, AccessRequest $request, ?array $types = null): array
    {
        $entries = array_values(array_filter($entries, fn (ClaimEntry $entry): bool => $entry->scopesByReference));
        if ($entries === [] || array_intersect(ScopeTypes::NEVER_IN_TOKEN, $types ?? array_keys($request->scopes)) === [] || AccessManifest::structureProblems($manifest) !== []) {
            return [];
        }
        $abilities = (array) $manifest['abilities'];
        $out = [];
        foreach (array_filter([$request->ability, AccessManifest::baseOf($request->ability, $abilities)], is_string(...)) as $name) {
            $ability = $abilities[$name] ?? null;
            foreach (is_array($ability) ? self::candidates($manifest, $entries, $name) : [] as $entry) {
                if (self::pathProblem($ability, $entry) === AccessDecision::SCOPE_UNRESOLVED
                    && ($types === null ? self::scopeProblem($entry, $request) === null : array_diff(array_keys($entry->scopes), $types, ['organization']) === [])) {
                    $out[$entry->assignment] = $entry->assignment;
                }
            }
        }

        return array_values($out);
    }

    /**
     * Rechte je Eintrag, unabhängig von einem Objekt: was dieser Weg in seinem eigenen Geltungsbereich gibt. Der zweite Faktor
     * gilt als bestätigt, weil ihn erst die Aktion verlangt.
     *
     * @internal für {@see AccessCheck::effectiveRights()}
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>|list<PlatformEntry>  $entries
     * @return list<array{ClaimEntry|PlatformEntry, list<string>}>
     */
    public static function rights(array $manifest, array $entries, string $actor, bool $stale): array
    {
        if (AccessManifest::structureProblems($manifest) !== []) {
            return [];
        }
        $known = [];   // Recht und Kontext → Eigenschaften oder Grund der Verweigerung
        $definition = function (string $ability, string $context) use (&$known, $manifest, $actor, $stale): array|string {
            return $known[$context.' '.$ability] ??= self::usable($manifest, $ability, $context, $actor, $stale, true, true);
        };
        $covers = function (string $ability, ClaimEntry $target) use (&$covers, $manifest, $entries, $definition): bool {
            $properties = $definition($ability, 'organization');
            if (is_string($properties)) {
                return false;
            }
            $scopes = array_map(fn (string $id): array => [$id], $target->scopes);
            $request = new AccessRequest($ability, $scopes['organization'][0] ?? '', $scopes);
            foreach (self::candidates($manifest, array_values(array_filter($entries, fn (object $entry): bool => $entry instanceof ClaimEntry)), $ability) as $entry) {
                if (self::pathProblem($properties, $entry) === null && self::scopeProblem($entry, $request) === null) {
                    $base = AccessManifest::baseOf($ability, (array) $manifest['abilities']);

                    return $base === null || $covers($base, $target);
                }
            }

            return false;
        };
        $out = [];
        foreach ($entries as $entry) {
            $rights = [];
            foreach ((array) ($manifest['roles'][$entry->role] ?? []) as $ability) {
                $properties = $definition($ability, $entry instanceof PlatformEntry ? 'platform' : 'organization');
                if (is_string($properties)) {
                    continue;
                }
                $base = $entry instanceof PlatformEntry ? null : AccessManifest::baseOf($ability, (array) $manifest['abilities']);
                if ($entry instanceof PlatformEntry || (self::pathProblem($properties, $entry) === null && ($base === null || $covers($base, $entry)))) {
                    $rights[] = $ability;
                }
            }
            $out[] = [$entry, $rights];
        }

        return $out;
    }

    /**
     * Geltungsbereiche zweier Wege zugleich; null, wenn ein Typ in beiden mit verschiedenen IDs steht.
     *
     * @param  array<string, string>  $one
     * @param  array<string, string>  $other
     * @return array<string, string>|null
     */
    private static function merge(array $one, array $other): ?array
    {
        foreach ($other as $type => $id) {
            if (isset($one[$type]) && ($type === 'organization' ? strtolower($one[$type]) !== strtolower($id) : $one[$type] !== $id)) {
                return null;
            }
            $one[$type] ??= $id;
        }

        return $one;
    }

    /**
     * Eigenschaften des Rechts, wenn die Prüfungen vor den Wegen bestehen; sonst der Grund der Verweigerung.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, mixed>|string
     */
    private static function ability(array $manifest, string $name, string $context, string $actor, bool $stale, bool $stepUp, bool $secondFactor = false): array|string
    {
        return AccessManifest::structureProblems($manifest) !== [] ? AccessDecision::MANIFEST_INVALID
            : self::usable($manifest, $name, $context, $actor, $stale, $stepUp, $secondFactor);
    }

    /**
     * Wie {@see ability()}, für ein schon geprüftes Manifest.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, mixed>|string
     */
    private static function usable(array $manifest, string $name, string $context, string $actor, bool $stale, bool $stepUp, bool $secondFactor): array|string
    {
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
        // Zugang ohne Konto: nie besonders schützenswerte, privilegierte oder erhöht geschützte Rechte, was auch immer das Manifest sagt (R13, E44; #630). Die Ausnahme UT9 prüft GuestEntries
        if ($actor === RoleClaim::GUEST && ($ability['protection'] !== 'normal' || $ability['sensitive'] !== false || ($ability[AccessManifest::ELEVATED] ?? false) !== false)) {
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
        // erhöhter Schutz (E77 d): Personen sind mit zweitem Faktor angemeldet; Servicekonten nur, wenn das Manifest sie zulässt
        if (($ability[AccessManifest::ELEVATED] ?? false) === true && $actor !== RoleClaim::SERVICE && ! $secondFactor && ! $stepUp) {
            return AccessDecision::SECOND_FACTOR;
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
        // eine Delegation eines Rechts mit erhöhtem Schutz ist immer befristet (E77 f)
        if (($ability['expiry_required'] === true || ($entry->delegated && ($ability[AccessManifest::ELEVATED] ?? false) === true)) && $entry->validUntil === null) {
            return AccessDecision::EXPIRY_REQUIRED;
        }
        $types = (array) $ability['scope_types'];
        if (($entry->scopes === [] && ! $entry->scopesByReference) || array_diff(array_keys($entry->scopes), $types) !== []
            || ($entry->scopesByReference && array_intersect(ScopeTypes::NEVER_IN_TOKEN, $types) === [])) {
            return AccessDecision::SCOPE_TYPE;
        }

        // per Verweis (IA14): Die Geltungsbereiche sind unvollständig, ohne Auflösung gibt der Eintrag kein Recht
        return $entry->scopesByReference ? AccessDecision::SCOPE_UNRESOLVED : null;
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
