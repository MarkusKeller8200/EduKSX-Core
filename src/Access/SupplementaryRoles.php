<?php

namespace EduKSX\Core\Access;

use Closure;
use DateTimeImmutable;

/**
 * Zusatzrollen (docs/KONZEPT-ROLLEN.md E133; Architektur DB-Standard RS12 d; #698): Grundrollen, die es nur zusätzlich zu
 * einer anderen Rolle desselben Kontos und im selben Geltungsbereich gibt, nur als lokale Zuweisung, nie aus Ident.
 *
 * Heute genau eine: `transition.delivery_reviewer` («Prüfung der eigenen Lieferung»), zusätzlich zur abgebenden
 * Schulverwaltung mit gleichem Übertritt und gleicher abgebender Schulgemeinde. Vergeben wird sie mit
 * {@see Assignments::requestSupplement()}; der Geltungsbereich kommt dabei aus der Grundzuweisung.
 *
 * - Immer ein Antrag mit zweiter Person, nie für sich selbst, nur an ein Konto mit zweitem Faktor.
 * - Nie delegiert, nie als Stellvertretung, nie für Zugänge ohne Konto oder Servicekonten; keine eigene Rolle darunter.
 * - Sie endet mit ihrer Grundzuweisung (Entzug, Sperre, Ablauf) und lebt nicht von selbst wieder auf.
 * - Ihre Modulrollen gehören nur ihr, ihre geschützten Rechte hat im Bereich `transition` keine andere Funktionsrolle: weder
 *   nach der Vorlage noch nach der Zuordnung einer Schule. Einträge eines Tokens auf einem anderen Weg zählen nicht.
 *
 * **Pflichten des Moduls:** beim Abschluss der Lieferung die Zusatzrolle entziehen und den Stand bei jedem Abruf prüfen, den
 * zweiten Faktor je Zweck neu verlangen (höchstens 10 Minuten; das Step-up des Core zählt auch die Anmeldung), nur den
 * gelieferten Stand der eigenen Schulgemeinde zeigen und nie nach dem Namen einer Modulrolle entscheiden, nur über
 * {@see AccessCheck} oder das Gate.
 *
 * @experimental
 */
final class SupplementaryRoles
{
    public const DELIVERY_REVIEWER = 'transition.delivery_reviewer';

    /** Zusatzrolle → [Grundrollen, Geltungsbereiche (alle Pflicht, keine weiteren), davon gleich wie bei der Grundzuweisung]. */
    private const RULES = [
        self::DELIVERY_REVIEWER => [
            'bases' => ['transition.administration', 'transition.administration_head'],
            'scopes' => ['organization', 'transition', 'sending_organization'],
            'shared' => ['transition', 'sending_organization'],
        ],
    ];

    /** @var (Closure(string, string): bool)|null */
    private static ?Closure $secondFactor = null;

    /** Ist das eine Zusatzrolle? */
    public static function is(?string $role): bool
    {
        return $role !== null && isset(self::RULES[$role]);
    }

    /** Kann eine Zusatzrolle auf dieser Rolle beruhen? */
    public static function isBase(?string $role): bool
    {
        return array_filter(self::RULES, fn (array $rule): bool => in_array($role, $rule['bases'], true)) !== [];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::RULES);
    }

    /**
     * Verstösse der Zuweisung gegen die Form einer Zusatzrolle; leer bei jeder anderen Rolle.
     *
     * @return list<string>
     */
    public static function formProblems(Assignment $assignment): array
    {
        $rule = self::RULES[(string) $assignment->functionRole] ?? null;
        if ($rule === null) {
            return [];
        }
        $problems = [];
        if ($assignment->delegatedFrom !== null || $assignment->substituteFor !== null) {
            $problems[] = 'Diese Zusatzrolle lässt sich weder delegieren noch als Stellvertretung vergeben (RS4, RS12).';
        }
        if (array_diff($rule['scopes'], array_keys($assignment->scopes)) !== [] || array_diff(array_keys($assignment->scopes), $rule['scopes']) !== []) {
            $problems[] = 'Diese Zusatzrolle gilt genau für '.implode(', ', $rule['scopes']).' (RS12).';
        }

        return $problems;
    }

    /**
     * Beruht die Zusatzrolle auf einer dieser Zuweisungen? Ob die Zuweisungen gelten, hat der Aufrufer geprüft.
     *
     * @param  iterable<Assignment>  $held  wirksame Zuweisungen desselben Kontos in derselben Organisation
     * @param  DateTimeImmutable|null  $until  so lange muss die Grundzuweisung mindestens laufen
     */
    public static function supported(Assignment $assignment, iterable $held, ?DateTimeImmutable $until = null): bool
    {
        if (! self::is($assignment->functionRole)) {
            return true;
        }
        $end = self::carriedUntil($assignment, $held);

        return $end !== null && ($until === null || $end >= $until);
    }

    /**
     * Wie lange tragen diese Zuweisungen die Zusatzrolle? Es zählt nur eine nicht delegierte Grundrolle aus dem Katalog mit
     * gleichem und nicht engerem Geltungsbereich und einem Ende; null, wenn keine trägt.
     *
     * @param  iterable<Assignment>  $held
     */
    public static function carriedUntil(Assignment $assignment, iterable $held): ?DateTimeImmutable
    {
        $rule = self::RULES[(string) $assignment->functionRole] ?? null;
        $end = null;
        if ($rule === null) {
            return null;
        }
        foreach ($held as $base) {
            if (! in_array($base->functionRole, $rule['bases'], true) || $base->delegatedFrom !== null || $base->validUntil === null
                || array_diff(array_keys($base->scopes), $rule['scopes']) !== []) {
                continue;
            }
            $same = true;
            foreach ($rule['shared'] as $type) {
                $same = $same && isset($base->scopes[$type], $assignment->scopes[$type]) && $base->scopes[$type] === $assignment->scopes[$type];
            }
            $end = $same ? max($end ?? $base->validUntil, $base->validUntil) : $end;
        }

        return $end;
    }

    /**
     * Woran erkennt der Core, ob ein Konto einen zweiten Faktor hat (Organisation, Konto)? Ab Werk fragt er die
     * Kontoverwaltung des Moduls; ohne Antwort gibt es keine Zusatzrolle.
     *
     * @param  (Closure(string, string): bool)|null  $callback
     */
    public static function secondFactorUsing(?Closure $callback): void
    {
        self::$secondFactor = $callback;
    }

    /** @internal */
    public static function hasSecondFactor(string $organizationId, string $subject): bool
    {
        return self::$secondFactor !== null && (self::$secondFactor)($organizationId, $subject);
    }

    /**
     * Modulrollen, die nach der Vorlage des Moduls nur eine Zusatzrolle gibt.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function moduleRoles(array $manifest): array
    {
        $out = [];
        $template = is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [];
        foreach (self::keys() as $role) {
            $out = [...$out, ...array_filter(is_array($template[$role] ?? null) ? $template[$role] : [], is_string(...))];
        }

        return array_values(array_unique($out));
    }

    /**
     * Geschützte Rechte, die nach der Vorlage eine Zusatzrolle gibt: besonders schützenswert, privilegiert, mit erhöhtem Schutz
     * oder ein Export. Im Bereich der Zusatzrolle erhält sie keine andere Funktionsrolle.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    private static function protectedAbilities(array $manifest): array
    {
        $out = [];
        $roles = is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [];
        $defined = is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [];
        foreach (self::moduleRoles($manifest) as $moduleRole) {
            foreach (is_array($roles[$moduleRole] ?? null) ? $roles[$moduleRole] : [] as $ability) {
                $definition = is_string($ability) ? ($defined[$ability] ?? null) : null;
                if (is_string($ability) && is_array($definition) && (($definition['sensitive'] ?? true) !== false || ($definition['protection'] ?? '') !== 'normal'
                    || ($definition[AccessManifest::ELEVATED] ?? false) !== false || str_starts_with(explode('.', $ability)[1] ?? '', 'export'))) {
                    $out[$ability] = $ability;
                }
            }
        }

        return array_values($out);
    }

    /**
     * Gibt diese Modulrolle einer anderen Funktionsrolle etwas, das nur die Zusatzrolle geben darf? Null, wenn nein, sonst der
     * Grund. Die aufnehmende Schule darf dieselben Rechte über ihre eigenen Rollen haben (RS12 a), die abgebende nicht.
     *
     * @internal für {@see RoleMapping}
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  string|null  $base  Grundrolle der Funktionsrolle ({@see CustomRole::base()})
     */
    public static function mappingProblem(array $manifest, ?string $base, string $moduleRole): ?string
    {
        if (self::is($base)) {
            return null;
        }
        if (in_array($moduleRole, self::moduleRoles($manifest), true)) {
            return 'gehört nur einer Zusatzrolle (E133)';
        }
        $granted = is_array($manifest['roles'] ?? null) && is_array($manifest['roles'][$moduleRole] ?? null) ? $manifest['roles'][$moduleRole] : [];

        return $base !== null && AssignmentRules::areaOf($base) === 'transition' && array_intersect(array_filter($granted, is_string(...)), self::protectedAbilities($manifest)) !== []
            ? 'enthält ein geschütztes Recht einer Zusatzrolle; im Bereich «transition» gibt es nur sie (E133)' : null;
    }

    /**
     * Verstösse des Manifests: Modulrolle und geschützte Rechte gehören im Bereich nur der Zusatzrolle, und jedes geschützte
     * Recht verlangt beim Zugriff den frischen zweiten Faktor, ein Ende und das Protokoll, nur für Personen.
     *
     * @internal für {@see AccessManifest}
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function manifestProblems(array $manifest): array
    {
        if (self::moduleRoles($manifest) === []) {
            return [];
        }
        $problems = [];
        foreach ((array) $manifest['function_roles'] as $functionRole => $moduleRoles) {
            foreach (is_array($moduleRoles) ? array_filter($moduleRoles, is_string(...)) : [] as $moduleRole) {
                $why = self::mappingProblem($manifest, (string) $functionRole, $moduleRole);
                if ($why !== null) {
                    $problems[] = "function_roles «{$functionRole}»: «{$moduleRole}» {$why}.";
                }
            }
        }
        foreach (self::protectedAbilities($manifest) as $ability) {
            $definition = $manifest['abilities'][$ability];
            if (($definition['step_up'] ?? null) !== true || ($definition['expiry_required'] ?? null) !== true || ($definition['audit'] ?? null) !== true || ($definition['actors'] ?? null) !== ['person']) {
                $problems[] = "Recht «{$ability}» einer Zusatzrolle: «step_up», «expiry_required» und «audit» müssen true sein, «actors» nur person (E133).";
            }
        }

        return $problems;
    }

    /**
     * Einträge ohne jene, die Modulrolle oder geschützte Rechte einer Zusatzrolle auf einem anderen Weg geben, etwa aus einer
     * Zuordnung in Ident oder im Modul vergeben (RS12 d).
     *
     * @internal für {@see AccessState::allowed()} und {@see IdentClaims}
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries
     * @return list<ClaimEntry>
     */
    public static function withoutDetours(array $manifest, array $entries): array
    {
        return self::moduleRoles($manifest) === [] ? $entries : array_values(array_filter($entries, function (ClaimEntry $entry) use ($manifest): bool {
            if (self::is($entry->sourceRole)) {
                return ! $entry->inherited && ! $entry->delegated;
            }
            // eine eigene Rolle der abgebenden Seite heisst org.transition.…; der Bereich steht im Schlüssel (S10)
            $area = AssignmentRules::areaOf($entry->sourceRole);

            return self::mappingProblem($manifest, $area === 'transition' ? 'transition' : null, $entry->role) === null;
        }));
    }
}
