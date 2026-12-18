<?php

namespace EduKSX\Core\Access;

use Closure;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Gates von Laravel für das neue Rollenmodell (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung»,
 * Festlegung F8, Etappe 2a, #148): Je Recht des Manifests (Schema 2) ein Gate, das über {@see AccessCheck} entscheidet.
 *
 *     AccessGates::register(fn (mixed $user): ?RoleClaim => $request->attributes->get('eduksx.role_claim'));
 *
 *     Gate::allows('pupils.read', $pupil);                              // $pupil implements AccessScoped
 *     Gate::allows('pupils.read', [['class' => ['class-3a']]]);         // Geltungsbereiche direkt
 *     Gate::allows('pupils.create');                                    // ohne Objekt: nur Wege für die ganze Organisation
 *
 * `$claimOf` liefert den geprüften Claim der laufenden Anfrage oder null (dann verweigert). Die Zielorganisation ist
 * die des Claims (R22). Es gibt keinen Super-Admin, der an der Prüfung vorbeikommt, und kein `Gate::before`: Jedes
 * Recht läuft über Zuweisung, Geltungsbereich und Sperrstand. Ein Argument, das weder {@see AccessScoped} noch eine
 * Liste von Geltungsbereichen ist, wird verweigert (R34).
 *
 * Gilt nur mit `eduksx.access.schema` = 2 und gültigem Manifest; das bisherige Modell registriert seine Gates weiter
 * über {@see Abilities::registerGates()} (E32). Produktiv erst, wenn Etappe 2a abgeschlossen ist (Anmeldung, #162).
 *
 * @experimental
 */
final class AccessGates
{
    /**
     * @param  Closure(mixed): (RoleClaim|null)  $claimOf  Geprüfter Claim der laufenden Anfrage zur Person
     *
     * @throws LogicException wenn das Manifest nicht Schema 2 oder ungültig ist
     */
    public static function register(Closure $claimOf): void
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        $problems = AccessManifest::problems($manifest);
        if ($problems !== []) {
            throw new LogicException('Gates nach Schema 2 brauchen ein gültiges Berechtigungsmanifest: '.implode(' | ', $problems));
        }
        /** @var array{abilities: array<string, mixed>} $manifest */
        foreach (array_keys($manifest['abilities']) as $ability) {
            Gate::define($ability, fn (mixed $user, mixed $subject = null): bool => self::allows($claimOf, $user, $ability, $subject));
        }
    }

    /**
     * Entscheid mit Erklärung für dasselbe Recht und Objekt wie das Gate (für Inspektor und Protokoll).
     *
     * @param  Closure(mixed): (RoleClaim|null)  $claimOf
     */
    public static function decide(Closure $claimOf, mixed $user, string $ability, mixed $subject = null): AccessDecision
    {
        $claim = $user === null ? null : $claimOf($user);
        $scopes = self::scopesOf($subject);
        if (! $claim instanceof RoleClaim || $scopes === null) {
            return new AccessDecision(false, AccessDecision::NO_PATH, $ability);
        }

        return AccessCheck::decide($claim, new AccessRequest($ability, $claim->organizationId, $scopes));
    }

    /** @param  Closure(mixed): (RoleClaim|null)  $claimOf */
    private static function allows(Closure $claimOf, mixed $user, string $ability, mixed $subject): bool
    {
        return self::decide($claimOf, $user, $ability, $subject)->allowed;
    }

    /**
     * Geltungsbereiche des Objekts; null, wenn das Argument nicht verstanden wird (dann verweigert).
     *
     * @return array<string, list<string>>|null
     */
    private static function scopesOf(mixed $subject): ?array
    {
        if ($subject === null) {
            return [];
        }
        $scopes = $subject instanceof AccessScoped ? $subject->accessScopes() : $subject;
        if (! is_array($scopes)) {
            return null;
        }
        $clean = [];
        foreach ($scopes as $type => $ids) {
            if (! is_string($type) || ! ScopeTypes::has($type) || ! is_array($ids) || ! array_is_list($ids)) {
                return null;
            }
            foreach ($ids as $id) {
                if (! is_string($id)) {
                    return null;
                }
            }
            $clean[$type] = $ids;
        }

        return $clean;
    }
}
