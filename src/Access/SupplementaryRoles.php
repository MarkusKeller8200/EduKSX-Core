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
 * - Ihre Modulrollen gehören nur ihr: weder der Vorlage noch der Zuordnung einer Schule nach einer anderen Funktionsrolle.
 *   Einträge eines Tokens, die sie auf einem anderen Weg geben, zählen nicht.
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
     * Beruht die Zusatzrolle auf einer dieser Zuweisungen: Grundrolle aus dem Katalog, nicht delegiert, gleicher
     * Geltungsbereich und nicht enger? Ob die Zuweisungen gelten, hat der Aufrufer geprüft.
     *
     * @param  iterable<Assignment>  $held  wirksame Zuweisungen desselben Kontos in derselben Organisation
     * @param  DateTimeImmutable|null  $until  so lange muss die Grundzuweisung mindestens laufen
     */
    public static function supported(Assignment $assignment, iterable $held, ?DateTimeImmutable $until = null): bool
    {
        $rule = self::RULES[(string) $assignment->functionRole] ?? null;
        if ($rule === null) {
            return true;
        }
        foreach ($held as $base) {
            if (! in_array($base->functionRole, $rule['bases'], true) || $base->delegatedFrom !== null
                || array_diff(array_keys($base->scopes), $rule['scopes']) !== []
                || ($until !== null && $base->validUntil !== null && $base->validUntil < $until)) {
                continue;
            }
            $same = true;
            foreach ($rule['shared'] as $type) {
                $same = $same && isset($base->scopes[$type], $assignment->scopes[$type]) && $base->scopes[$type] === $assignment->scopes[$type];
            }
            if ($same) {
                return true;
            }
        }

        return false;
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
     * Verstösse des Manifests: Eine Modulrolle einer Zusatzrolle steht bei keiner anderen Funktionsrolle.
     *
     * @internal für {@see AccessManifest}
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function manifestProblems(array $manifest): array
    {
        $own = self::moduleRoles($manifest);
        $problems = [];
        foreach ($own === [] ? [] : (array) $manifest['function_roles'] as $functionRole => $moduleRoles) {
            foreach (self::is((string) $functionRole) || ! is_array($moduleRoles) ? [] : array_intersect($own, array_filter($moduleRoles, is_string(...))) as $moduleRole) {
                $problems[] = "function_roles «{$functionRole}»: «{$moduleRole}» gehört nur einer Zusatzrolle (E133).";
            }
        }

        return $problems;
    }

    /**
     * Einträge ohne jene, die eine Modulrolle einer Zusatzrolle auf einem anderen Weg geben, etwa aus einer Zuordnung in Ident
     * oder im Modul vergeben (RS12 d).
     *
     * @internal für {@see AccessState::allowed()}
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries
     * @return list<ClaimEntry>
     */
    public static function withoutDetours(array $manifest, array $entries): array
    {
        $own = self::moduleRoles($manifest);

        return $own === [] ? $entries : array_values(array_filter($entries,
            fn (ClaimEntry $entry): bool => ! in_array($entry->role, $own, true) || (self::is($entry->sourceRole) && ! $entry->inherited && ! $entry->delegated)));
    }
}
