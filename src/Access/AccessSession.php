<?php

namespace EduKSX\Core\Access;

use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Quelle der Zuweisungen einer Sitzung, an einer einzigen Stelle (Architektur KONZEPT-ROLLEN §8h MX2 bis MX5, MX7;
 * docs/KONZEPT-ROLLEN.md E108; #442). Sie steht mit der Anmeldung fest: Eine Anmeldung bei Ident macht die Sitzung zu
 * einer Sitzung über Ident, jede andere ist lokal. Massgebend ist der Anbieter, den der Core bei der Anmeldung in der
 * Sitzung vermerkt; er bleibt, auch wenn das Token fehlt oder abläuft. Dann gelten keine Rollen, nie die lokalen.
 *
 *     AccessGates::register(
 *         fn ($user) => AccessSession::roleClaim(request(), $organizationId, $user->id, $factorAt),
 *         fn ($user) => AccessSession::platformClaim(request(), $user->id, $factorAt),
 *     );
 *     AccessSession::hint(request());   // warum fehlen Funktionen? fester Code für den Hinweis an die Person
 *
 * Meldet ein Modul Personen nicht über den Core bei Ident an, vermerkt es den Anbieter selbst
 * (`Federation::SESSION_PROVIDER`).
 *
 * @experimental
 */
final class AccessSession
{
    /** Lokal angemeldet, das Konto ist mit Ident verknüpft: nur Grundrechte (MX5). Texte: `eduksx::access.session_…`. */
    public const LINKED = 'linked';

    /** Über Ident angemeldet, aber ohne gültiges Token: neu anmelden (MX4). */
    public const RENEW = 'renew';

    /** Über einen anderen Anbieter angemeldet: nur Grundrechte (MX7). */
    public const PROVIDER = 'provider';

    /** Quelle dieser Anfrage: {@see AccessState::LOCAL} oder {@see AccessState::IDENT}. */
    public static function source(Request $request): string
    {
        if (! AccessState::beside()) {
            return AccessState::defaultSource();
        }

        return self::viaIdent($request) ? AccessState::IDENT : AccessState::LOCAL;
    }

    /**
     * Passt der Claim zur laufenden Sitzung? Ohne Sitzung (Schnittstelle, Hintergrundlauf) steht die Quelle allein im
     * geprüften Token. Gibt es nur eine Quelle, ist nichts zu wählen.
     *
     * @internal für {@see AccessCheck}
     */
    public static function accepts(RoleClaim|PlatformClaim $claim): bool
    {
        if (! AccessState::beside()) {
            // lokaler Teil aus: kein lokaler Claim; keine Adresse von Ident: kein Claim aus Ident (MX21)
            return $claim->source === (AccessState::connected() ? AccessState::IDENT : AccessState::LOCAL);
        }
        $request = self::current();
        if ($request === null) {
            return true;
        }

        return $claim->source === self::source($request) && ($claim->source === AccessState::IDENT || self::localRolesApply($request));
    }

    /**
     * Claim der Organisation für diese Sitzung: über Ident der geprüfte aus der Anfrage, sonst der lokale. Null, wenn
     * keiner vorliegt oder er für eine andere Organisation gilt.
     *
     * @param  int|null  $secondFactorAt  Zeitpunkt (Unix) der letzten Bestätigung mit zweitem Faktor, nur für die lokale Sitzung
     */
    public static function roleClaim(Request $request, string $organizationId, string $account, ?int $secondFactorAt = null, ?string $sessionId = null): ?RoleClaim
    {
        if (self::source($request) === AccessState::IDENT) {
            $claim = $request->attributes->get(AccessGates::ROLE_CLAIM);

            return $claim instanceof RoleClaim && $claim->organizationId === strtolower($organizationId) ? $claim : null;
        }

        return AccessState::enabled() && AccessState::local() && self::localRolesApply($request)
            ? LocalClaim::forAccount($organizationId, $account, $secondFactorAt, $sessionId) : null;
    }

    /** Wie {@see roleClaim()}, für die Plattform. */
    public static function platformClaim(Request $request, string $account, ?int $secondFactorAt = null, ?string $sessionId = null): ?PlatformClaim
    {
        if (self::source($request) === AccessState::IDENT) {
            $claim = $request->attributes->get(AccessGates::PLATFORM_CLAIM);

            return $claim instanceof PlatformClaim ? $claim : null;
        }

        return AccessState::enabled() && AccessState::local() && self::localRolesApply($request)
            ? LocalClaim::forPlatform($account, $secondFactorAt, $sessionId) : null;
    }

    /**
     * Warum fehlen dieser Person Funktionen? {@see LINKED}, {@see PROVIDER}, {@see RENEW} oder null. Das Modul zeigt den
     * Hinweis statt leerer Seiten und verlinkt die Anmeldung über Ident.
     */
    public static function hint(Request $request): ?string
    {
        $account = Federation::currentAccount();
        if ($account === null || ! AccessState::enabled() || ! AccessState::connected()) {
            return null;
        }
        if (self::viaIdent($request)) {
            return $request->attributes->has(AccessGates::ROLE_CLAIM) || $request->attributes->has(AccessGates::PLATFORM_CLAIM)
                || ! $request->attributes->has(IdentClaims::FAILURE) && IdentClaims::providerKey($request) !== null ? null : self::RENEW;
        }

        return match (true) {
            LocalStanding::isLinked($account) => self::LINKED,
            ! self::localRolesApply($request) => self::PROVIDER,
            default => null,
        };
    }

    /**
     * Modulrollen der Plattform, die das Token dieser Sitzung dem handelnden Konto gibt (MX11): für die Vergabe lokaler
     * Rollen aus einer Sitzung über Ident. Null, wenn die laufende Sitzung nicht über Ident läuft oder einer anderen
     * Person gehört; leer ohne gültiges Token oder bei veraltetem Stand (R38).
     *
     * @internal für {@see PlatformAssignments}
     *
     * @return list<string>|null
     */
    public static function platformRolesOf(string $account): ?array
    {
        $entries = self::platformEntriesOf($account);

        return $entries === null ? null : array_values(array_unique(array_map(fn (PlatformEntry $entry): string => $entry->role, $entries)));
    }

    /**
     * Wie {@see platformRolesOf()}, mit den Einträgen des Tokens.
     *
     * @internal für {@see PlatformRelease}
     *
     * @return list<PlatformEntry>|null
     */
    public static function platformEntriesOf(string $account): ?array
    {
        $request = AccessState::beside() ? self::current() : null;
        if ($request === null || ! self::viaIdent($request) || Federation::currentAccount() !== $account) {
            return null;
        }
        $claim = $request->attributes->get(AccessGates::PLATFORM_CLAIM);
        if (! $claim instanceof PlatformClaim || $claim->source !== AccessState::IDENT || $claim->actor !== RoleClaim::PERSON
            || AccessState::isStale(AccessState::PLATFORM, AccessState::IDENT)) {   // R38
            return [];
        }

        return AccessState::allowedPlatform($claim);
    }

    /**
     * Handelt das Konto in der laufenden Anfrage mit seinen lokalen Rollen (MX3)? Ohne Ident und ausserhalb einer
     * eigenen Sitzung (Befehl, Hintergrundlauf): ja.
     *
     * @internal für {@see Assignments} und {@see PlatformAssignments}
     */
    public static function actsLocally(string $account): bool
    {
        $request = AccessState::beside() ? self::current() : null;

        return $request === null || Federation::currentAccount() !== $account
            || (self::source($request) === AccessState::LOCAL && self::localRolesApply($request));
    }

    /** Quelle der handelnden Person für das Protokoll (MX16); null ohne Ident. */
    public static function actingSource(): ?string
    {
        if (! AccessState::connected()) {
            return null;
        }
        $request = self::current();

        return $request === null ? (AccessState::beside() ? AccessState::LOCAL : AccessState::IDENT) : self::source($request);
    }

    /**
     * Angabe der Quelle für einen Eintrag der Rechteverwaltung (MX16).
     *
     * @internal
     *
     * @return array{source?: string}
     */
    public static function logSource(): array
    {
        $source = self::actingSource();

        return $source === null ? [] : ['source' => $source];
    }

    /** Sitzung über Entra ID, Google oder einen nicht mehr eingerichteten Anbieter: in `mixed` und `federated` ohne lokale Rollen (MX7). */
    private static function localRolesApply(Request $request): bool
    {
        return self::provider($request) === null || AuthMode::current() === 'local';
    }

    private static function viaIdent(Request $request): bool
    {
        $key = self::provider($request);
        if ($key === null) {
            return false;
        }
        if ($key === config('eduksx.federation.ident_provider')) {
            return true;   // Ident ohne eigene Art des Anbieters eingerichtet
        }
        try {
            return Federation::provider($key)?->isIdent() ?? true;   // Anbieter unbekannt: keine lokalen Rollen
        } catch (InvalidArgumentException) {
            return true;
        }
    }

    private static function provider(Request $request): ?string
    {
        $key = $request->hasSession() ? $request->session()->get(Federation::SESSION_PROVIDER) : null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    private static function current(): ?Request
    {
        $request = app()->bound('request') ? request() : null;

        return $request instanceof Request && $request->hasSession() ? $request : null;
    }
}
