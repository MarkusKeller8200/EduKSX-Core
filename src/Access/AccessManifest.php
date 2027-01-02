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
 * Erhöhter Schutz (E77, #282): `elevated` ist freiwillig und gilt ohne Angabe als `false`; die Schemaversion bleibt 2.
 * - Ein Recht trägt `elevated` genau dann, wenn seine Aktion auf `_protected` endet (`pupils.read_protected`).
 * - `elevated` verlangt `protection: privileged`, `audit: true`, `sensitive: false` und `inheritable: false`. Gäste
 *   sind damit ausgeschlossen (E44). Lässt es Servicekonten zu, verlangt es `expiry_required` (E77 j).
 * - Ist die Aktion weder `read_protected` noch `write_protected`, sagt das Recht mit `export` (true oder false), ob es
 *   Felder bekannt gibt (`pupils.download_protected`). Mit `export: true` verlangt es `step_up` (E77 d, F128).
 * - Jedes solche Recht hat ein Grundrecht, das im selben Geltungsbereich wirken muss (E77 h): für
 *   `<ressource>.read_protected` ist es `<ressource>.read`, für alle übrigen `<ressource>.read_protected`. Nennt ein
 *   Modul sein Leserecht anders, gibt es das Grundrecht mit `base_ability` an (nur zusammen mit `elevated`). Das
 *   Grundrecht steht im Manifest, gehört zur selben Ressource, hat denselben Kontext, und die Kette der Grundrechte endet bei einem Recht ohne
 *   `elevated`. `scope_types` ist eine Teilmenge der Geltungsbereiche des Grundrechts.
 *
 * Fachliche Plattformrolle (E87, #326; Architektur KONZEPT-ROLLEN RO13): `functional_platform_roles` ist freiwillig
 * und nennt Plattformrollen, die in der leichten Stufe vergeben werden dürfen ({@see PlatformAssignments::grant()}):
 *
 *         'roles' => ['moderation' => ['proposals.moderate'], …],
 *         'functional_platform_roles' => ['moderation'],
 *
 * - Ohne Kennzeichnung gilt für jede Plattformrolle E41 mit zweiter Person (FP1).
 * - Gekennzeichnet werden nur Modulrollen, deren Rechte alle im Kontext `platform` liegen. Jedes Recht ist fachlich
 *   (`category: functional`) und weder `sensitive` noch `elevated`, noch mit `approval`, noch mit Schutzklasse
 *   `system` (FP2). Was das Schema nicht prüfen kann (keine Personendaten Dritter über den Anzeigenamen hinaus, keine
 *   Suche oder Liste über Beitragende, kein endgültiges Löschen, keine Aussenwirkung), hält die Datenschutzprüfung
 *   des Moduls je Rolle fest.
 *
 * Zugangsrolle (E109, E114, #493): `'access_role' => 'member'` ist freiwillig und kennzeichnet die eine Modulrolle ohne Rechte, mit der
 * Mitarbeitende ein Konto erhalten ({@see AccessRole}). Jede andere Modulrolle ohne Rechte ist nur für die Governance zulässig.
 *
 * Rechteübersicht (E119, #506): `'overview_roles' => ['subject_lead']` ist freiwillig und nennt fachliche Modulrollen, die auch
 * Mitarbeitende ohne diese Rolle ausgegraut sehen ({@see RightsOverview}). Regeln: {@see OverviewRoles}.
 *
 * Rollen im Modul vergeben (E121, #509): `'assignable_roles' => ['editor']` ist freiwillig und nennt fachliche Modulrollen, die die
 * Verwaltung des Moduls an einer Schule vergeben darf; gespeichert wird in Ident. Regeln: {@see AssignableRoles}.
 *
 * Betriebsrolle und Vergaberecht (Architektur SB7, #555): `'operator_role' => 'platform_operator'` und `'grant_ability' => 'platform.assign'`
 * sind freiwillig und nur im Modus `platform` oder `hybrid` zulässig. Regeln: {@see PlatformRoleSource}.
 *
 * Eingeschränkte Bearbeitung (E84, #318): Ein Recht mit der Aktion `restrict_processing` hat die feste Kombination
 * `protection: privileged`, `step_up`, `audit`, nicht `sensitive`, nicht `elevated`, nicht vererbbar, nicht
 * delegierbar, nur Personen als Akteur und den Kontext `organization` (E84 b). Das Leserecht `<ressource>.read` steht
 * im Manifest; `scope_types` ist eine Teilmenge davon. Ab Werk erhält es nur `governance.subject_access` (E84 f).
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

    /** Freiwillige Eigenschaft «erhöhter Schutz» (E77); ohne Angabe false. */
    public const ELEVATED = 'elevated';

    /**
     * Eigenschaft «gibt Felder mit erhöhtem Schutz bekannt» (F128, #296): Pflicht bei `elevated`, wenn die Aktion nicht
     * `read_protected` oder `write_protected` ist; sonst nicht zulässig.
     */
    public const EXPORT = 'export';

    /** Aktion des Rechts für die eingeschränkte Bearbeitung (E84 a). */
    public const RESTRICT_ACTION = 'restrict_processing';

    /** Einzige Grundrolle, die das Recht ab Werk erhält (E84 f). */
    public const RESTRICT_DEFAULT_ROLE = 'governance.subject_access';

    /** Endung der Aktion eines Rechts mit erhöhtem Schutz (E77 b). */
    public const PROTECTED_SUFFIX = '_protected';

    private const ABILITY_FIELDS = [...self::FLAGS, 'protection', 'category', 'actors', 'scope_types', 'label', 'scope_action', 'context', self::ELEVATED, 'base_ability', self::EXPORT, self::GUEST_ENTRY];

    /**
     * Kennzeichnung für die einzige Ausnahme im Zugang ohne Konto (Architektur KONZEPT-IDENT UT9 b; {@see GuestEntries}):
     * `['purpose' => Zweck in einem Satz, 'fields' => Schlüssel der Felder]`. Nur in keiner Modulrolle.
     */
    public const GUEST_ENTRY = 'guest_entry';

    /**
     * Aktionen eines gekennzeichneten Rechts, immer je Kind: selbst Erfasstes (`create`, `*_own`), dazu lesen und die Rückseite drucken
     * mit Angaben der abgebenden Lehrpersonen derselben Klasse (`*_class`, #690). Nie Liste, Suche, Sammelauftrag oder Export (UT9 c, e, i).
     */
    public const GUEST_ENTRY_ACTIONS = ['create', 'read_own', 'write_own', 'update_own', 'delete_own', 'read_class', 'print_class'];

    /** Freiwillige Liste der fachlichen Plattformrollen (E87, Architektur RO13 FP1); ohne Angabe leer. */
    public const FUNCTIONAL_PLATFORM_ROLES = 'functional_platform_roles';

    /** Freiwillige Kennzeichnung der Zugangsrolle (GR1, #493): eine Modulrolle ohne Rechte; ohne Angabe keine. */
    public const ACCESS_ROLE = 'access_role';

    /** Freiwillige Liste der Modulrollen, die die Rechteübersicht ausgegraut zeigt (RU5, #506); ohne Angabe keine. */
    public const OVERVIEW_ROLES = 'overview_roles';

    /**
     * Freiwillige Liste der Modulrollen, die sich im Modul vergeben lassen (Architektur VM18, #509). Auch eine leere Liste ist eine
     * Angabe: Sie sagt Ident, dass der Core des Moduls die neuen Felder des Tokens kennt (VM20).
     */
    public const ASSIGNABLE_ROLES = 'assignable_roles';

    /** Betriebsrolle des Moduls (Architektur SB7, #555); ohne Angabe gilt die Konfiguration. */
    public const OPERATOR_ROLE = 'operator_role';

    /** Recht, das fachliche Plattformrollen in der leichten Stufe vergibt (Architektur SB7, #555). */
    public const GRANT_ABILITY = 'grant_ability';

    private const TOP_LEVEL = ['schema', 'mode', 'abilities', 'roles', 'function_roles', self::FUNCTIONAL_PLATFORM_ROLES, self::ACCESS_ROLE, self::OVERVIEW_ROLES, self::ASSIGNABLE_ROLES, self::OPERATOR_ROLE, self::GRANT_ABILITY];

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
        return [...self::structureProblems($access), ...AccessRole::problems($access), ...OverviewRoles::problems($access), ...AssignableRoles::problems($access), ...PlatformRoleSource::problems($access)];
    }

    /**
     * Wie {@see problems()}, ohne die Regeln der Zugangsrolle (GR1, GR2). Für die Prüfung eines Zugriffs: Im freigegebenen
     * Stand ({@see ManifestRelease::filter()}) ist eine Modulrolle leer, solange ihre Rechte auf die Freigabe warten. Das
     * Manifest wäre sonst ungültig, und unveränderte Rechte fielen weg.
     *
     * @internal für {@see AccessResolver}
     *
     * @param  array<array-key, mixed>  $access  Inhalt von `eduksx.access`
     * @return list<string>
     */
    public static function structureProblems(array $access): array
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
        foreach (array_keys($contexts) as $name) {
            if (is_array($abilities[$name]) && ($abilities[$name][self::ELEVATED] ?? false) === true) {
                $problems = [...$problems, ...self::baseProblems($name, $abilities, $contexts)];
            }
            if (self::restrictsProcessing($name)) {
                $problems = [...$problems, ...self::restrictReadProblems($name, $abilities, $contexts)];
            }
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
                if (array_key_exists(self::GUEST_ENTRY, $definition)) {
                    $problems[] = "Modulrolle «{$role}»: «{$ability}» steht in keiner Modulrolle; es gilt nur mit einer Freigabe je Zugang (UT9 g).";
                }
                if (is_string($definition['category'] ?? null)) {
                    $categories[$definition['category']][] = "«{$ability}»";
                }
                $roleContexts[$role][$contexts[$ability]] = true;
            }
            if (isset($categories['functional']) && (isset($categories['technical']) || isset($categories['access']))) {
                $other = [...$categories['technical'] ?? [], ...$categories['access'] ?? []];
                $problems[] = "Modulrolle «{$role}» mischt Fachrechte (".implode(', ', $categories['functional']).') mit technischen Rechten oder Rechten der Rechteverwaltung ('.implode(', ', $other).') (E21, R6).';
            }
            if (count($roleContexts[$role]) > 1) {
                $problems[] = "Modulrolle «{$role}» mischt Plattform- und Organisationsrechte (R45).";
            }
        }

        $problems = [...$problems, ...self::functionalProblems($access[self::FUNCTIONAL_PLATFORM_ROLES] ?? [], $roles, $abilities, $contexts)];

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
                } elseif ($functionRole !== self::RESTRICT_DEFAULT_ROLE && self::grantsRestriction($roles, $role)) {
                    $problems[] = "function_roles «{$functionRole}»: «{$role}» enthält das Recht für die eingeschränkte Bearbeitung; ab Werk erhält es nur «".self::RESTRICT_DEFAULT_ROLE.'» (E84 f).';
                }
            }
        }

        // Rolle und Rechte für das Protokoll der Plattform gehören dem Core (RO16, PP1, PP4)
        return [...$problems, ...SupplementaryRoles::manifestProblems($access), ...PlatformAudit::reservedProblems($access)];
    }

    /**
     * Fachliche Plattformrollen (E87, FP1, FP2): bekannte Modulrollen, alle Rechte im Kontext der Plattform, fachlich,
     * ohne `sensitive`, `elevated`, `approval` und Schutzklasse `system`.
     *
     * @param  array<array-key, mixed>  $roles
     * @param  array<array-key, mixed>  $abilities
     * @param  array<string, string>  $contexts  Recht → Kontext
     * @return list<string>
     */
    private static function functionalProblems(mixed $marked, array $roles, array $abilities, array $contexts): array
    {
        $list = self::stringList($marked);
        if ($list === null) {
            return ['access.'.self::FUNCTIONAL_PLATFORM_ROLES.': Liste von Modulrollen erwartet (E87).'];
        }
        $problems = [];
        if (count(array_unique($list)) !== count($list)) {
            $problems[] = 'access.'.self::FUNCTIONAL_PLATFORM_ROLES.': jede Modulrolle nur einmal.';
        }
        foreach (array_unique($list) as $role) {
            $granted = $roles[$role] ?? null;
            if (! is_array($granted) || $granted === []) {
                $problems[] = "Fachliche Plattformrolle «{$role}»: unbekannte oder leere Modulrolle (E87).";

                continue;
            }
            foreach ($granted as $ability) {
                if (! is_string($ability) || ! isset($contexts[$ability]) || ! is_array($abilities[$ability] ?? null)) {
                    continue;   // unbekanntes Recht meldet schon die Prüfung der Modulrolle
                }
                /** @var array<string, mixed> $definition */
                $definition = $abilities[$ability];
                $why = match (true) {
                    $contexts[$ability] !== 'platform' => 'liegt nicht im Kontext platform',
                    ($definition['category'] ?? null) !== 'functional' => 'ist kein Fachrecht (category: functional)',
                    ($definition['sensitive'] ?? null) !== false => 'ist sensitive',
                    ($definition[self::ELEVATED] ?? false) !== false => 'hat erhöhten Schutz (elevated)',
                    ($definition['approval'] ?? null) !== false => 'verlangt eine Freigabe (approval)',
                    ($definition['protection'] ?? null) === 'system' => 'hat die Schutzklasse system',
                    default => null,
                };
                if ($why !== null) {
                    $problems[] = "Fachliche Plattformrolle «{$role}»: Das Recht «{$ability}» {$why}; vergeben wird die Rolle nach E41 (FP2).";
                }
            }
        }

        return $problems;
    }

    /**
     * Fachliche Plattformrollen des Manifests (E87); leer ohne Angabe oder bei ungültiger Angabe.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function functionalPlatformRoles(array $manifest): array
    {
        return array_values(array_unique(self::stringList($manifest[self::FUNCTIONAL_PLATFORM_ROLES] ?? []) ?? []));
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
     * Die Liste für die Rechteübersicht zählt nicht: Sie ändert kein Recht (RU5). Die der vergebbaren Rollen zählt (VM18).
     *
     * @param  array<array-key, mixed>  $access
     */
    public static function fingerprint(array $access): string
    {
        unset($access[self::OVERVIEW_ROLES]);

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
        $guestEntry = array_key_exists(self::GUEST_ENTRY, $definition);
        if (($sensitive || in_array($definition['protection'] ?? null, ['privileged', 'system'], true)) && in_array('guest', $actors ?? [], true) && ! $guestEntry) {
            $problems[] = "Recht «{$name}»: Ein privilegiertes oder besonders schützenswertes Recht lässt «guest» nicht zu (E44, R13).";
        }

        return [...$problems, ...($guestEntry ? self::guestEntryProblems($name, $definition, $actors ?? [], $scopeTypes ?? []) : []), ...self::elevatedProblems($name, $definition, $actors ?? []), ...self::restrictProblems($name, $definition, $actors ?? [], $mode)];
    }

    /**
     * Ist das Recht für die Erfassung durch abgebende Lehrpersonen ohne Konto gekennzeichnet (UT9 b)?
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function guestEntry(array $manifest, string $ability): bool
    {
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;

        return is_array($definition) && array_key_exists(self::GUEST_ENTRY, $definition);
    }

    /**
     * Ausnahme nach UT9: feste Kombination der Eigenschaften, Zweck und Felder.
     *
     * @param  array<array-key, mixed>  $definition
     * @param  list<string>  $actors
     * @param  list<string>  $scopeTypes
     * @return list<string>
     */
    private static function guestEntryProblems(string $name, array $definition, array $actors, array $scopeTypes): array
    {
        $problems = [];
        foreach (['sensitive' => true, 'protection' => 'normal', 'category' => 'functional'] as $key => $value) {
            if (($definition[$key] ?? null) !== $value) {
                $problems[] = "Recht «{$name}»: «guest_entry» verlangt «{$key}: ".json_encode($value).'» (UT9 b).';
            }
        }
        if (($definition[self::ELEVATED] ?? false) !== false) {
            $problems[] = "Recht «{$name}»: «guest_entry» gibt es nie mit erhöhtem Schutz (UT9 b, E44).";
        }
        if ($actors !== [RoleClaim::GUEST]) {
            $problems[] = "Recht «{$name}»: «guest_entry» gilt nur für «actors: guest»; die Schule erhält ein eigenes Recht (UT9 e).";
        }
        if (! in_array(GuestEntries::SCOPE, $scopeTypes, true)) {
            $problems[] = "Recht «{$name}»: «guest_entry» verlangt den Geltungsbereich «".GuestEntries::SCOPE.'» (UT9 a).';
        }
        if (! in_array(self::action($name), self::GUEST_ENTRY_ACTIONS, true)) {
            $problems[] = "Recht «{$name}»: «guest_entry» gilt je Kind, ändern nur selbst Erfasstes; zulässige Aktionen: ".implode(', ', self::GUEST_ENTRY_ACTIONS).' (UT9 c, e).';
        }
        $entry = $definition[self::GUEST_ENTRY];
        $purpose = is_array($entry) ? ($entry['purpose'] ?? null) : null;
        $fields = is_array($entry) ? self::stringList($entry['fields'] ?? null) : null;
        if (! is_array($entry) || array_diff(array_keys($entry), ['purpose', 'fields']) !== [] || ! is_string($purpose) || trim($purpose) === '' || mb_strlen($purpose) > 200
            || $fields === null || $fields === [] || preg_grep('/^[a-z][a-z0-9_]{0,59}$/', $fields) !== $fields) {
            $problems[] = "Recht «{$name}»: «guest_entry» nennt «purpose» (ein Satz, höchstens 200 Zeichen) und «fields» (Schlüssel der Felder) (UT9 b).";
        }

        return $problems;
    }

    /** Recht für die eingeschränkte Bearbeitung (E84 a): Aktion `restrict_processing`. */
    public static function restrictsProcessing(string $ability): bool
    {
        return self::action($ability) === self::RESTRICT_ACTION;
    }

    /**
     * Enthält die Modulrolle ein Recht für die eingeschränkte Bearbeitung?
     *
     * @param  array<array-key, mixed>  $roles  `roles` des Manifests
     */
    public static function grantsRestriction(array $roles, string $role): bool
    {
        foreach (is_array($roles[$role] ?? null) ? $roles[$role] : [] as $ability) {
            if (is_string($ability) && self::restrictsProcessing($ability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Eingeschränkte Bearbeitung (E84 b): feste Kombination der Eigenschaften.
     *
     * @param  array<array-key, mixed>  $definition
     * @param  list<string>  $actors
     * @return list<string>
     */
    private static function restrictProblems(string $name, array $definition, array $actors, string $mode): array
    {
        if (! self::restrictsProcessing($name)) {
            return [];
        }
        $problems = [];
        $fixed = ['protection' => 'privileged', 'step_up' => true, 'audit' => true, 'sensitive' => false, 'inheritable' => false, 'delegable' => false];
        foreach ($fixed as $key => $value) {
            if (($definition[$key] ?? null) !== $value) {
                $problems[] = "Recht «{$name}»: Die eingeschränkte Bearbeitung verlangt «{$key}: ".json_encode($value).'» (E84 b).';
            }
        }
        if (($definition[self::ELEVATED] ?? false) === true) {
            $problems[] = "Recht «{$name}»: Die eingeschränkte Bearbeitung ist kein Recht mit erhöhtem Schutz (E84 b).";
        }
        if ($actors !== [RoleClaim::PERSON]) {
            $problems[] = "Recht «{$name}»: Die eingeschränkte Bearbeitung setzen und aufheben nur Personen, nie Gäste oder Servicekonten (E84 b).";
        }
        if (self::contextOf($definition, $mode) !== 'organization') {
            $problems[] = "Recht «{$name}»: Die eingeschränkte Bearbeitung gilt in der Organisation, nicht im Plattformkontext (E84 b).";
        }

        return $problems;
    }

    /**
     * Eingeschränkte Bearbeitung (E84 b): Das Leserecht der Ressource steht im Manifest, und der Geltungsbereich geht
     * nie weiter als dieses.
     *
     * @param  array<array-key, mixed>  $abilities
     * @param  array<string, string>  $contexts
     * @return list<string>
     */
    private static function restrictReadProblems(string $name, array $abilities, array $contexts): array
    {
        $read = self::resourceOf($name).'.read';
        if (! isset($contexts[$read]) || ! is_array($abilities[$read] ?? null)) {
            return ["Recht «{$name}»: Das Leserecht «{$read}» fehlt im Manifest (E84 b)."];
        }
        $own = is_array($abilities[$name]['scope_types'] ?? null) ? $abilities[$name]['scope_types'] : [];
        $base = is_array($abilities[$read]['scope_types'] ?? null) ? $abilities[$read]['scope_types'] : [];

        return array_diff($own, $base) === [] ? [] : ["Recht «{$name}»: Die Geltungsbereiche gehen nie weiter als die von «{$read}» (E84 b)."];
    }

    /** Ressource eines Rechts (Teil vor dem letzten Punkt). */
    public static function resourceOf(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? $name : substr($name, 0, $dot);
    }

    /**
     * Erhöhter Schutz (E77): feste Kombination der Eigenschaften und Schlüssel, der zur Eigenschaft passt.
     *
     * @param  array<array-key, mixed>  $definition
     * @param  list<string>  $actors
     * @return list<string>
     */
    private static function elevatedProblems(string $name, array $definition, array $actors): array
    {
        $problems = [];
        if (array_key_exists(self::EXPORT, $definition) && (($definition[self::ELEVATED] ?? false) !== true || ! self::declaresExport($name))) {
            $problems[] = "Recht «{$name}»: «export» gibt es nur bei einem Recht mit «elevated», das nicht read_protected oder write_protected heisst (F128).";
        }
        if (array_key_exists(self::ELEVATED, $definition) && ! is_bool($definition[self::ELEVATED])) {
            $problems[] = "Recht «{$name}»: «elevated» ist true oder false (E77 o).";
        }
        $elevated = ($definition[self::ELEVATED] ?? false) === true;
        $suffix = str_ends_with($name, self::PROTECTED_SUFFIX);
        if ($suffix && ! $elevated) {
            $problems[] = "Recht «{$name}»: Ein Recht auf «_protected» trägt «elevated: true» (E77 b).";
        }
        if ($elevated && ! $suffix) {
            $problems[] = "Recht «{$name}»: Ein Recht mit «elevated» heisst <ressource>.<aktion>_protected (E77 b).";
        }
        if (! $elevated) {
            if (array_key_exists('base_ability', $definition)) {
                $problems[] = "Recht «{$name}»: «base_ability» gibt es nur zusammen mit «elevated» (E77 h).";
            }

            return $problems;
        }
        foreach (['protection' => 'privileged', 'audit' => true, 'sensitive' => false, 'inheritable' => false] as $field => $expected) {
            if (($definition[$field] ?? null) !== $expected) {
                $problems[] = "Recht «{$name}» hat erhöhten Schutz: «{$field}» muss ".var_export($expected, true).' sein (E77 c).';
            }
        }
        if (in_array(RoleClaim::SERVICE, $actors, true) && ($definition['expiry_required'] ?? null) !== true) {
            $problems[] = "Recht «{$name}» hat erhöhten Schutz und lässt Servicekonten zu: «expiry_required» muss true sein (E77 j).";
        }
        if (self::declaresExport($name)) {
            if (! is_bool($definition[self::EXPORT] ?? null)) {
                $problems[] = "Recht «{$name}» hat erhöhten Schutz: «export» fehlt oder ist nicht true/false (F128).";
            } elseif ($definition[self::EXPORT] === false && str_starts_with(self::action($name), 'export')) {
                $problems[] = "Recht «{$name}» heisst Export: «export» muss true sein (F128).";
            }
            if (self::isExport($name, $definition) && ($definition['step_up'] ?? null) !== true) {
                $problems[] = "Recht «{$name}» exportiert Felder mit erhöhtem Schutz: «step_up» muss true sein (E77 d).";
            }
        }
        if (array_key_exists('base_ability', $definition) && (! is_string($definition['base_ability']) || preg_match(Abilities::PATTERN, $definition['base_ability']) !== 1)) {
            $problems[] = "Recht «{$name}»: «base_ability» nennt ein Recht <ressource>.<aktion> (E77 h).";
        }

        return $problems;
    }

    /**
     * Grundrecht (E77 h): steht im Manifest, gleicher Kontext, Kette ohne Kreis bis zu einem Recht ohne `elevated`,
     * Geltungsbereiche nie weiter als beim Grundrecht.
     *
     * @param  array<array-key, mixed>  $abilities
     * @param  array<string, string>  $contexts
     * @return list<string>
     */
    private static function baseProblems(string $name, array $abilities, array $contexts): array
    {
        $base = self::baseOf($name, $abilities);
        if ($base === null || ! isset($contexts[$base])) {
            return ["Recht «{$name}»: Das Grundrecht «".($base ?? '?').'» fehlt im Manifest; ein Recht mit erhöhtem Schutz wirkt nur zusammen mit ihm (E77 h).'];
        }
        $problems = [];
        if (substr($base, 0, (int) strrpos($base, '.')) !== substr($name, 0, (int) strrpos($name, '.'))) {
            $problems[] = "Recht «{$name}»: Das Grundrecht «{$base}» gehört zu einer anderen Ressource (E77 h).";
        }
        if ($contexts[$base] !== $contexts[$name]) {
            $problems[] = "Recht «{$name}»: Das Grundrecht «{$base}» hat einen anderen Kontext (E77 h, R45).";
        }
        /** @var array<array-key, mixed> $own */
        $own = $abilities[$name];
        /** @var array<array-key, mixed> $baseDefinition */
        $baseDefinition = $abilities[$base];
        $ownTypes = self::stringList($own['scope_types'] ?? null) ?? [];
        $baseTypes = self::stringList($baseDefinition['scope_types'] ?? null) ?? [];
        if (array_diff($ownTypes, $baseTypes) !== []) {
            $problems[] = "Recht «{$name}»: Geltungsbereiche nie weiter als beim Grundrecht «{$base}» (E77 h).";
        }
        $seen = [$name => true];
        $current = $name;
        while (($next = self::baseOf($current, $abilities)) !== null && is_array($abilities[$next] ?? null) && ($abilities[$next][self::ELEVATED] ?? false) === true) {
            if (isset($seen[$next])) {
                $problems[] = "Recht «{$name}»: Die Kette der Grundrechte bildet einen Kreis (E77 h).";

                break;
            }
            $seen[$next] = true;
            $current = $next;
        }

        return $problems;
    }

    /**
     * Grundrecht eines Rechts mit erhöhtem Schutz (E77 h): `base_ability`, sonst `<ressource>.read` für
     * `read_protected` und `<ressource>.read_protected` für alle übrigen. Null ohne `elevated`.
     *
     * @param  array<array-key, mixed>  $abilities  Rechte des Manifests
     */
    public static function baseOf(string $name, array $abilities): ?string
    {
        $definition = $abilities[$name] ?? null;
        if (! is_array($definition) || ($definition[self::ELEVATED] ?? false) !== true) {
            return null;
        }
        if (array_key_exists('base_ability', $definition)) {
            return is_string($definition['base_ability']) ? $definition['base_ability'] : null;
        }
        $resource = substr($name, 0, (int) strrpos($name, '.'));

        return self::action($name) === 'read'.self::PROTECTED_SUFFIX ? $resource.'.read' : $resource.'.read'.self::PROTECTED_SUFFIX;
    }

    /**
     * Hat das Recht erhöhten Schutz (E77)?
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function elevated(array $manifest, string $ability): bool
    {
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;

        return is_array($definition) && ($definition[self::ELEVATED] ?? false) === true;
    }

    /**
     * Gibt das Recht Felder mit erhöhtem Schutz bekannt (E77 d, F128)? Dann verlangt es `step_up`, und ein erlaubter
     * Zugriff steht 5 Jahre als `access.decision.exported` im Protokoll. Fehlt die Angabe `export`, gilt es als Export.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function exports(array $manifest, string $ability): bool
    {
        if (! self::elevated($manifest, $ability)) {
            return false;
        }
        /** @var array<array-key, mixed> $definition */
        $definition = $manifest['abilities'][$ability];

        return self::isExport($ability, $definition);
    }

    /** @param  array<array-key, mixed>  $definition  Recht mit `elevated` */
    private static function isExport(string $name, array $definition): bool
    {
        return self::declaresExport($name)
            && (($definition[self::EXPORT] ?? null) !== false || str_starts_with(self::action($name), 'export'));
    }

    /** Verlangt der Name bei `elevated` die Angabe `export`? Nur Lesen und Schreiben kommen ohne aus. */
    private static function declaresExport(string $name): bool
    {
        return ! in_array(self::action($name), ['read'.self::PROTECTED_SUFFIX, 'write'.self::PROTECTED_SUFFIX], true);
    }

    /**
     * Ist das Recht besonders schützenswert (`sensitive`, R5)? Erlaubte Zugriffe damit bleiben 5 Jahre im
     * Sicherheitsprotokoll (E81).
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function sensitive(array $manifest, string $ability): bool
    {
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;

        return is_array($definition) && ($definition['sensitive'] ?? false) === true;
    }

    /** Aktion eines Rechts (Teil nach dem letzten Punkt). */
    private static function action(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? $name : substr($name, $dot + 1);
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
