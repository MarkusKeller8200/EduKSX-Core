<?php

namespace EduKSX\Core\Access;

/**
 * Berechtigungsmanifest eines Moduls, Schema 2 (docs/KONZEPT-ROLLEN.md «Berechtigungsmanifest», Etappe 2a, #148).
 *
 * Das Manifest steht in `config/eduksx.php` unter `access` und nennt Rechte mit allen Eigenschaften (R16),
 * Modulrollen und die Vorlage der Zuordnung Funktionsrolle → Modulrollen:
 *
 *     'access' => [
 *         'schema' => 2,
 *         'mode' => 'organization',                  // organization, platform oder hybrid
 *         'abilities' => [
 *             'pupils.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal',
 *                               'category' => 'functional', 'actors' => ['person'],
 *                               'sensitive' => false, 'approval' => false, 'step_up' => false,
 *                               'expiry_required' => false, 'audit' => true,
 *                               'scope_types' => ['organization', 'site', 'class'],
 *                               'label' => 'Lernende lesen'],
 *         ],
 *         'roles' => ['reader' => ['pupils.read']],
 *         'function_roles' => ['pedagogy.teacher' => ['reader']],
 *     ],
 *
 * Geprüft wird streng: Jede Eigenschaft ist Pflicht, unbekannte Felder und Werte werden abgewiesen (E34), ebenso
 * widersprüchliche Angaben (E43, E44) und Modulrollen, die technische oder Rechteverwaltungsrechte mit Fachrechten
 * mischen (E21). Fehlt `schema`, gilt das bisherige Modell unverändert weiter (E32); dann ist diese Klasse nicht
 * zuständig, sondern {@see Abilities}.
 *
 * Festgelegt in Etappe 2a («Offen je Etappe»):
 * - `scope_action` (OAuth-Scope) ist freiwillig. Ohne Angabe ist das Recht über ein Token mit Scopes nicht erreichbar.
 * - `context` (`organization` oder `platform`) je Recht ist im Modus `hybrid` Pflicht; sonst folgt er dem Modus.
 * - Rechte im Kontext `platform` haben keine Geltungsbereiche (`scope_types` leer), alle übrigen mindestens einen.
 * - Rechte im Kontext `platform` sind mindestens `privileged` und verlangen `step_up` (E65); `guest` ist damit nie
 *   Akteur eines Plattformrechts (E64).
 * - Eine Modulrolle nennt nur Rechte, keine anderen Modulrollen.
 *
 * @experimental
 */
final class AccessManifest
{
    public const SCHEMA = 2;

    public const MODES = ['organization', 'platform', 'hybrid'];

    public const CONTEXTS = ['organization', 'platform'];

    public const CATEGORIES = ['functional', 'technical', 'access', 'governance'];

    public const ACTORS = ['person', 'guest', 'service'];

    public const PROTECTIONS = ['normal', 'privileged', 'system'];

    /** Eigenschaften eines Rechts mit Ja/Nein (R16); alle sind Pflicht. */
    public const FLAGS = ['inheritable', 'delegable', 'sensitive', 'approval', 'step_up', 'expiry_required', 'audit'];

    private const ABILITY_FIELDS = [...self::FLAGS, 'protection', 'category', 'actors', 'scope_types', 'label', 'scope_action', 'context'];

    private const TOP_LEVEL = ['schema', 'mode', 'abilities', 'roles', 'function_roles'];

    /**
     * Schemaversion eines Manifests: 1 = bisheriges Modell (kein `schema`, E32), sonst die genannte Zahl; 0, wenn die
     * Angabe keine ganze Zahl ist.
     *
     * @param  array<array-key, mixed>  $access
     */
    public static function schema(array $access): int
    {
        if (! array_key_exists('schema', $access) || $access['schema'] === null) {
            return 1;
        }

        return is_int($access['schema']) ? $access['schema'] : 0;
    }

    /**
     * Prüft ein Manifest nach Schema 2; leer, wenn alles stimmt.
     *
     * @param  array<array-key, mixed>  $access  Inhalt von `eduksx.access`
     * @return list<string>
     */
    public static function problems(array $access): array
    {
        if (self::schema($access) !== self::SCHEMA) {
            return ['access.schema: Unterstützt wird Version '.self::SCHEMA.'; ohne Angabe gilt das bisherige Modell (E32).'];
        }
        $problems = [];
        foreach (array_diff(array_keys($access), self::TOP_LEVEL) as $unknown) {
            $problems[] = "access.{$unknown}: unbekannte Angabe.";
        }
        $mode = $access['mode'] ?? null;
        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            return [...$problems, 'access.mode: organization, platform oder hybrid.'];
        }
        foreach (['abilities', 'roles', 'function_roles'] as $part) {
            if (! is_array($access[$part] ?? [])) {
                return [...$problems, "access.{$part}: Liste erwartet."];
            }
        }
        /** @var array<array-key, mixed> $abilities */
        $abilities = $access['abilities'] ?? [];
        /** @var array<array-key, mixed> $roles */
        $roles = $access['roles'] ?? [];
        /** @var array<array-key, mixed> $functionRoles */
        $functionRoles = $access['function_roles'] ?? [];

        $contexts = [];   // Recht → Kontext, nur für gültig benannte Rechte
        foreach ($abilities as $name => $definition) {
            $name = (string) $name;
            if (preg_match(Abilities::PATTERN, $name) !== 1) {
                $problems[] = "Recht «{$name}»: Schema <ressource>.<aktion>.";

                continue;
            }
            if (! is_array($definition)) {
                $problems[] = "Recht «{$name}»: Eigenschaften fehlen (R16).";

                continue;
            }
            $problems = [...$problems, ...self::abilityProblems($name, $definition, $mode)];
            $contexts[$name] = self::contextOf($definition, $mode);
        }

        $roleContexts = [];   // Modulrolle → Kontexte ihrer Rechte
        foreach ($roles as $role => $granted) {
            $role = (string) $role;
            if (preg_match(Abilities::ROLE_PATTERN, $role) !== 1) {
                $problems[] = "Modulrolle «{$role}»: Kleinbuchstaben, Ziffern, «_».";
            }
            if (! is_array($granted) || ! array_is_list($granted)) {
                $problems[] = "Modulrolle «{$role}»: Liste von Rechten erwartet.";

                continue;
            }
            $categories = [];
            $roleContexts[$role] = [];
            foreach ($granted as $ability) {
                if (! is_string($ability) || ! isset($contexts[$ability])) {
                    $problems[] = "Modulrolle «{$role}»: unbekanntes Recht «".(is_string($ability) ? $ability : '?').'».';

                    continue;
                }
                /** @var array<string, mixed> $definition */
                $definition = $abilities[$ability];
                if (($definition['protection'] ?? null) === 'system') {
                    $problems[] = "Modulrolle «{$role}»: «{$ability}» hat die Schutzklasse system und gehört nur dem Plattformbetrieb (R8).";
                }
                if (is_string($definition['category'] ?? null)) {
                    $categories[$definition['category']] = true;
                }
                $roleContexts[$role][$contexts[$ability]] = true;
            }
            if (isset($categories['functional']) && (isset($categories['technical']) || isset($categories['access']))) {
                $problems[] = "Modulrolle «{$role}» mischt Fachrechte mit technischen Rechten oder Rechten der Rechteverwaltung (E21, R6).";
            }
            if (count($roleContexts[$role]) > 1) {
                $problems[] = "Modulrolle «{$role}» mischt Plattform- und Organisationsrechte (R45).";
            }
        }

        if ($mode === 'platform' && $functionRoles !== []) {
            $problems[] = 'access.function_roles: Ein Plattformmodul hat keine Zuordnung von Funktionsrollen (R45).';
        }
        foreach ($functionRoles as $functionRole => $mapped) {
            $functionRole = (string) $functionRole;
            if (! RoleCatalog::isAssignable($functionRole)) {
                $problems[] = "function_roles «{$functionRole}»: nur zuweisbare Grundrollen des Katalogs; Wurzel, Gruppe, Bereiche und eigene Rollen der Schule nicht (S2).";
            }
            if (! is_array($mapped) || ! array_is_list($mapped)) {
                $problems[] = "function_roles «{$functionRole}»: Liste von Modulrollen erwartet.";

                continue;
            }
            foreach ($mapped as $role) {
                if (! is_string($role) || ! isset($roleContexts[$role])) {
                    $problems[] = "function_roles «{$functionRole}»: unbekannte Modulrolle «".(is_string($role) ? $role : '?').'».';
                } elseif (isset($roleContexts[$role]['platform'])) {
                    $problems[] = "function_roles «{$functionRole}»: «{$role}» ist eine Plattformrolle und kein Ersatz für eine Zuweisung in der Organisation (R45).";
                }
            }
        }

        return $problems;
    }

    /**
     * Ist das Manifest gültig (Schema 2)?
     *
     * @param  array<array-key, mixed>  $access
     */
    public static function isValid(array $access): bool
    {
        return self::problems($access) === [];
    }

    /**
     * Version des Manifests (E24): Fingerabdruck über den Inhalt, unabhängig von der Reihenfolge der Einträge. Das
     * Modul nennt ihn bei jeder Prüfung; weicht er vom freigegebenen Stand ab, gelten die Regeln des Lebenszyklus.
     *
     * @param  array<array-key, mixed>  $access
     */
    public static function fingerprint(array $access): string
    {
        return hash('sha256', (string) json_encode(self::canonical($access), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<array-key, mixed>  $definition
     * @return list<string>
     */
    private static function abilityProblems(string $name, array $definition, string $mode): array
    {
        $problems = [];
        foreach (array_diff(array_keys($definition), self::ABILITY_FIELDS) as $unknown) {
            $problems[] = "Recht «{$name}»: unbekannte Eigenschaft «{$unknown}».";
        }
        foreach (self::FLAGS as $flag) {
            if (! is_bool($definition[$flag] ?? null)) {
                $problems[] = "Recht «{$name}»: «{$flag}» fehlt oder ist nicht true/false (R16).";
            }
        }
        foreach (['protection' => self::PROTECTIONS, 'category' => self::CATEGORIES] as $field => $allowed) {
            if (! is_string($definition[$field] ?? null) || ! in_array($definition[$field], $allowed, true)) {
                $problems[] = "Recht «{$name}»: «{$field}» muss ".implode(', ', $allowed).' sein (E34).';
            }
        }
        if (! is_string($definition['label'] ?? null) || trim($definition['label']) === '') {
            $problems[] = "Recht «{$name}»: «label» fehlt.";
        }
        $actors = self::stringList($definition['actors'] ?? null);
        if ($actors === null || $actors === [] || array_diff($actors, self::ACTORS) !== []) {
            $problems[] = "Recht «{$name}»: «actors» nennt mindestens einen Akteurstyp aus ".implode(', ', self::ACTORS).' (E34).';
        }
        if (array_key_exists('scope_action', $definition) && ! in_array($definition['scope_action'], Abilities::SCOPE_ACTIONS, true)) {
            $problems[] = "Recht «{$name}»: scope_action muss read, write, delete oder admin sein.";
        }

        $context = $definition['context'] ?? null;
        if ($mode === 'hybrid') {
            if (! is_string($context) || ! in_array($context, self::CONTEXTS, true)) {
                $problems[] = "Recht «{$name}»: Im Modus hybrid nennt jedes Recht «context» (organization oder platform, R45).";
            }
        } elseif ($context !== null && $context !== $mode) {
            $problems[] = "Recht «{$name}»: «context» widerspricht dem Modus «{$mode}».";
        }
        $scopeTypes = self::stringList($definition['scope_types'] ?? null);
        if ($scopeTypes === null) {
            $problems[] = "Recht «{$name}»: «scope_types» fehlt (R16).";
        } else {
            foreach ($scopeTypes as $type) {
                if (! ScopeTypes::has($type)) {
                    $problems[] = "Recht «{$name}»: unbekannter Geltungsbereich «{$type}» (E34).";
                }
            }
            $isPlatform = self::contextOf($definition, $mode) === 'platform';
            if ($isPlatform && $scopeTypes !== []) {
                $problems[] = "Recht «{$name}»: Ein Plattformrecht hat keine Geltungsbereiche einer Organisation (R45).";
            }
            if ($isPlatform && (($definition['protection'] ?? null) === 'normal' || ($definition['step_up'] ?? null) !== true)) {
                $problems[] = "Recht «{$name}»: Ein Plattformrecht ist mindestens «privileged» und verlangt «step_up» (E65); Gäste sind damit ausgeschlossen (E64).";
            }
            if (! $isPlatform && $scopeTypes === []) {
                $problems[] = "Recht «{$name}»: mindestens ein Geltungsbereich; «organization» wird nie aus einer leeren Liste abgeleitet (R34).";
            }
        }

        $sensitive = ($definition['sensitive'] ?? null) === true;
        if ($sensitive) {
            foreach (['approval' => true, 'audit' => true, 'inheritable' => false, 'delegable' => false] as $flag => $expected) {
                if (($definition[$flag] ?? null) !== $expected) {
                    $problems[] = "Recht «{$name}» ist besonders schützenswert: «{$flag}» muss ".($expected ? 'true' : 'false').' sein (E43, R5).';
                }
            }
            if (($definition['protection'] ?? null) === 'system') {
                $problems[] = "Recht «{$name}» ist besonders schützenswert und kann nicht «system» sein (R8).";
            }
        }
        if (($sensitive || in_array($definition['protection'] ?? null, ['privileged', 'system'], true)) && in_array('guest', $actors ?? [], true)) {
            $problems[] = "Recht «{$name}»: Ein privilegiertes oder besonders schützenswertes Recht lässt «guest» nicht zu (E44, R13).";
        }

        return $problems;
    }

    /**
     * Kontext eines Rechts im Manifest (`organization` oder `platform`, R45); null, wenn Manifest oder Recht fehlen.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function context(array $manifest, string $ability): ?string
    {
        $mode = $manifest['mode'] ?? null;
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;
        if (! is_string($mode) || ! in_array($mode, self::MODES, true) || ! is_array($definition)) {
            return null;
        }

        return self::contextOf($definition, $mode);
    }

    /**
     * Kontext eines Rechts: im Modus hybrid die Angabe des Rechts (ohne gültige Angabe: organization, der strengere
     * Kontext mit Mandant und Geltungsbereich), sonst der Modus.
     *
     * @param  array<array-key, mixed>  $definition
     */
    private static function contextOf(array $definition, string $mode): string
    {
        if ($mode !== 'hybrid') {
            return $mode;
        }

        return ($definition['context'] ?? null) === 'platform' ? 'platform' : 'organization';
    }

    /** @return list<string>|null Liste von Texten oder null, wenn der Wert keine solche Liste ist */
    private static function stringList(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }
        foreach ($value as $item) {
            if (! is_string($item)) {
                return null;
            }
        }

        /** @var list<string> $value */
        return $value;
    }

    /** Sortiert Schlüssel (und Listen von Texten) rekursiv, damit die Reihenfolge den Fingerabdruck nicht ändert. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (array_is_list($value)) {
            if (self::stringList($value) !== null) {
                sort($value);
            }

            return $value;
        }
        ksort($value);

        return $value;
    }
}
