<?php

namespace EduKSX\Core\Access;

use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Gates von Laravel für das neue Rollenmodell (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung»,
 * Festlegung F8, Etappe 2a, #148): Je Recht des Manifests (Schema 2) ein Gate, das über {@see AccessCheck} entscheidet.
 *
 *     AccessGates::registerFromRequest();   // Claims von Ident über die Middleware ResolveIdentClaims (#221)
 *     AccessGates::register(fn (mixed $user): ?RoleClaim => $request->attributes->get('eduksx.role_claim'));
 *
 *     Gate::allows('pupils.read', $pupil);                              // $pupil implements AccessScoped
 *     Gate::allows('pupils.read', [['class' => ['class-3a']]]);         // Geltungsbereiche direkt
 *     Gate::allows('pupils.create');                                    // ohne Objekt: nur Wege für die ganze Organisation
 *
 * `$claimOf` liefert den geprüften Claim der laufenden Anfrage oder null (dann verweigert). Die Zielorganisation ist
 * die des Claims (R22). Es gibt keinen Super-Admin, der an der Prüfung vorbeikommt, und kein `Gate::before`: Jedes
 * Recht läuft über Zuweisung, Geltungsbereich und Sperrstand. Ein Argument, das weder {@see AccessScoped} noch eine
 * Liste von Geltungsbereichen ist, wird verweigert (R34). Für ein Recht mit erhöhtem Schutz (E77 k) nennt das Objekt
 * zusätzlich über {@see AccessRecord} seine stabile Referenz; sonst wird verweigert.
 *
 * Nur für die Anzeige (Knopf, Menüpunkt) fragt ein Modul {@see shows()}: ohne Eintrag im Protokoll und ohne einen
 * Zugriff freizugeben (E107, #431). Vor jeder Aktion und vor jeder Ausgabe von Daten steht weiter das Gate.
 *
 * Gilt nur mit `eduksx.access.schema` = 2 und gültigem Manifest; das bisherige Modell registriert seine Gates weiter
 * über {@see Abilities::registerGates()} (E32). Produktiv erst, wenn Etappe 2a abgeschlossen ist (Anmeldung, #162).
 *
 * @experimental
 */
final class AccessGates
{
    /** Anfrage-Attribut mit dem geprüften {@see RoleClaim} (gesetzt von `ResolveIdentClaims` oder vom Modul). */
    public const ROLE_CLAIM = 'eduksx.role_claim';

    /** Anfrage-Attribut mit dem geprüften {@see PlatformClaim}. */
    public const PLATFORM_CLAIM = 'eduksx.platform_claim';

    /** Schlüssel im Container für die Quellen der Claims ({@see shows()}). */
    private const SOURCES = 'eduksx.access.gates.sources';

    /**
     * Gates mit den Claims aus der laufenden Anfrage (#221): Mit der Middleware `ResolveIdentClaims` braucht ein Modul
     * keinen eigenen Code zum Lesen des Tokens. Ohne Claim in der Anfrage wird verweigert.
     *
     * @throws LogicException wenn das Manifest nicht Schema 2 oder ungültig ist
     */
    public static function registerFromRequest(): void
    {
        self::register(
            fn (mixed $user): ?RoleClaim => self::fromRequest(self::ROLE_CLAIM, RoleClaim::class),
            fn (mixed $user): ?PlatformClaim => self::fromRequest(self::PLATFORM_CLAIM, PlatformClaim::class),
        );
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private static function fromRequest(string $attribute, string $class): ?object
    {
        if (! app()->bound('request')) {
            return null;
        }
        $claim = request()->attributes->get($attribute);

        return $claim instanceof $class ? $claim : null;
    }

    /**
     * @param  Closure(mixed): (RoleClaim|null)  $claimOf  Geprüfter Claim der laufenden Anfrage zur Person
     * @param  (Closure(mixed): (PlatformClaim|null))|null  $platformClaimOf  Geprüfter Claim der Plattform (E61); ohne
     *                                                                        ihn werden Rechte der Plattform verweigert
     *
     * @throws LogicException wenn das Manifest nicht Schema 2 oder ungültig ist
     */
    public static function register(Closure $claimOf, ?Closure $platformClaimOf = null): void
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        $problems = AccessManifest::problems($manifest);
        if ($problems !== []) {
            throw new LogicException('Gates nach Schema 2 brauchen ein gültiges Berechtigungsmanifest: '.implode(' | ', $problems));
        }
        app()->instance(self::SOURCES, [$claimOf, $platformClaimOf]);
        foreach (array_keys((array) ($manifest['abilities'] ?? [])) as $ability) {
            $ability = (string) $ability;
            Gate::define($ability, fn (mixed $user, mixed $subject = null): bool => self::decide($claimOf, $user, $ability, $subject, $platformClaimOf)->allowed);
        }
    }

    /**
     * Soll die Seite einen Knopf oder Menüpunkt zeigen? Sagt, ob das Recht der angemeldeten Person voraussichtlich gilt,
     * mit denselben Argumenten wie das Gate (E107, #431):
     *
     *     if (AccessGates::shows('terms.update', $term)) { … Knopf zeigen … }
     *     Gate::authorize('terms.update', $term);   // in der Aktion, immer
     *
     * - Kein Eintrag im Sicherheitsprotokoll, auch nicht bei einem Nein.
     * - Gibt nie etwas frei: nie statt des Gates, nie vor dem Laden oder Ausgeben von Daten.
     * - Der zweite Faktor gilt als bestätigt: Der Knopf bleibt sichtbar, die Aktion verlangt die Bestätigung. Auch ein
     *   nicht erreichbares Protokoll zeigt sich erst bei der Aktion (E68).
     * - Ohne angemeldete Person, ohne registrierte Gates oder bei einem unbekannten Recht: false.
     */
    public static function shows(string $ability, mixed $subject = null): bool
    {
        $user = call_user_func(Auth::userResolver());   // dieselbe Person wie im Gate
        if ($user === null || ! app()->bound(self::SOURCES)) {
            return false;
        }
        if (is_array($subject) && array_is_list($subject)) {
            $subject = $subject[0] ?? null;   // Schreibweise des Gates: Liste der Argumente
        }
        /** @var array{Closure(mixed): (RoleClaim|null), (Closure(mixed): (PlatformClaim|null))|null} $sources */
        $sources = app(self::SOURCES);
        [$claimOf, $platformClaimOf] = $sources;
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        if (AccessManifest::context($manifest, $ability) === 'platform') {
            $claim = $platformClaimOf === null || $subject !== null ? null : $platformClaimOf($user);

            return $claim instanceof PlatformClaim && AccessCheck::showsPlatform($claim, $ability);
        }
        $claim = $claimOf($user);
        $scopes = self::scopesOf($subject);
        if (! $claim instanceof RoleClaim || $scopes === null) {
            return false;
        }

        return AccessCheck::shows($claim, new AccessRequest($ability, $claim->organizationId, $scopes, $subject instanceof AccessRecord ? [$subject->accessRecord()] : []));
    }

    /** @internal für {@see RightsOverview} */
    public static function registered(): bool
    {
        return app()->bound(self::SOURCES);
    }

    /**
     * Claims der angemeldeten Person aus den registrierten Quellen, wie sie auch das Gate liest.
     *
     * @internal für {@see RightsOverview}
     *
     * @return array{RoleClaim|null, PlatformClaim|null}
     */
    public static function claims(mixed $user): array
    {
        if ($user === null || ! app()->bound(self::SOURCES)) {
            return [null, null];
        }
        /** @var array{Closure(mixed): (RoleClaim|null), (Closure(mixed): (PlatformClaim|null))|null} $sources */
        $sources = app(self::SOURCES);
        [$claimOf, $platformClaimOf] = $sources;

        return [$claimOf($user), $platformClaimOf === null ? null : $platformClaimOf($user)];
    }

    /**
     * Entscheid mit Erklärung für dasselbe Recht und Objekt wie das Gate (für Inspektor und Protokoll).
     *
     * @param  Closure(mixed): (RoleClaim|null)  $claimOf
     * @param  (Closure(mixed): (PlatformClaim|null))|null  $platformClaimOf
     */
    public static function decide(Closure $claimOf, mixed $user, string $ability, mixed $subject = null, ?Closure $platformClaimOf = null): AccessDecision
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        if (AccessManifest::context($manifest, $ability) === 'platform') {
            // eigener Kontext (R45): nur der Claim der Plattform, nie ein Objekt mit Geltungsbereichen
            $claim = $user === null || $platformClaimOf === null ? null : $platformClaimOf($user);
            if (! $claim instanceof PlatformClaim || $subject !== null) {
                return AccessCheck::denied($ability, $claim instanceof PlatformClaim ? $claim : null, 'platform');
            }

            return AccessCheck::decidePlatform($claim, $ability);
        }
        $claim = $user === null ? null : $claimOf($user);
        $scopes = self::scopesOf($subject);
        if (! $claim instanceof RoleClaim || $scopes === null) {
            return AccessCheck::denied($ability, $claim instanceof RoleClaim ? $claim : null, 'organization');
        }

        $records = $subject instanceof AccessRecord ? [$subject->accessRecord()] : [];

        return AccessCheck::decide($claim, new AccessRequest($ability, $claim->organizationId, $scopes, $records));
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
