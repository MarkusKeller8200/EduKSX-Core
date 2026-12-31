<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rechte der Rechteverwaltung und Schulpräsidium aus dem Claim von Ident (docs/KONZEPT-ROLLEN.md E102; EduKSX-Architektur
 * KONZEPT-ROLLEN §8a HI1–HI3, HI6, §8c EA3–EA6; #320, #339). Gemeinsam für {@see AuditHolds} und
 * {@see ProcessingRestrictions} im Betrieb mit Ident.
 *
 * - `access.*`-Rechte stehen nie im Manifest. Mit Ident gilt ein solches Recht nur aus einem Eintrag des Claims, dessen
 *   Quellrolle es nach der festen Vorlage (E27, {@see AccessAdministration}) hat: Geltungsbereich genau die ganze
 *   Organisation, nicht geerbt, nicht delegiert (F18, F35), nach dem Sperrstand erlaubt ({@see AccessState::allowed()}).
 *   Ein Eintrag entsteht nur, wenn die Zuordnung des Moduls der Funktionsrolle mindestens eine Modulrolle gibt.
 * - Die Kennung der Person ist `sub` des geprüften Tokens, zeichengenau (HI3, E58); den Aussteller legt die Prüfung
 *   des Tokens fest (nur ein Anbieter der Art `ident`, F98).
 * - Der Claim muss der Claim der laufenden Anfrage sein ({@see AccessGates::ROLE_CLAIM}); einen selbst gelesenen Claim
 *   nimmt der Baustein nicht an, weil `RoleClaim::read()` keine Signatur prüft.
 *
 * @internal
 */
final class ClaimAuthority
{
    /** Stufe der Besetzung, bei der der Weg über das Schulpräsidium offen sein kann (EA6, HI6). */
    public const ONE = 'one';

    /** Ident nicht erreichbar, Antwort ungültig oder nicht konfiguriert (im Protokoll). */
    public const UNAVAILABLE = 'unavailable';

    /** Entzug in den letzten 30 Tagen (EA7; im Protokoll). */
    public const WITHDRAWN = 'withdrawn';

    /**
     * Warnung für `eduksx:anmeldung-pruefen` (E102 h, P5): Mit Ident kommt `access.audit.hold` nur an, wenn das Modul
     * den Funktionsrollen der Vorlage mit diesem Recht mindestens eine Modulrolle zuordnet. Geprüft wird die Vorlage
     * des Manifests (`function_roles`); eine veröffentlichte Zuordnung kann davon abweichen. Null, wenn alles passt.
     */
    public static function holdMappingWarning(): ?string
    {
        $template = config('eduksx.access.function_roles', []);
        $missing = [];
        foreach (AccessAdministration::roles() as $role) {
            if (! AccessAdministration::grants($role, AccessAdministration::AUDIT_HOLD)) {
                continue;
            }
            $roles = is_array($template) ? ($template[$role] ?? []) : [];
            if (! is_array($roles) || $roles === []) {
                $missing[] = $role;
            }
        }

        return $missing === [] ? null : 'Halt mit Ident (E102 h): Die Vorlage des Manifests ordnet '.implode(' und ', $missing)
            .' keine Modulrolle zu. Ohne Modulrolle kommt das Recht access.audit.hold nicht im Token an, und niemand kann einen Halt beantragen. Eine Modulrolle zuordnen (z. B. eine Rolle mit Leserecht) und die Zuordnung veröffentlichen.';
    }

    /** Betrieb mit Ident mit eingeschaltetem Sperrstand? */
    public static function identMode(): bool
    {
        return AccessState::enabled() && AccessState::ident();
    }

    /** Ist der Claim der geprüfte Claim der laufenden Anfrage (P7)? */
    public static function fromRequest(RoleClaim $claim): bool
    {
        return app()->bound('request') && request()->attributes->get(AccessGates::ROLE_CLAIM) === $claim;
    }

    /**
     * Brauchbarer Claim einer Person für diese Organisation: aus der Anfrage, Person, gleiche Organisation, Sperrstand
     * aktuell (R38) und Version passend (E56).
     */
    public static function usable(RoleClaim $claim, string $organizationId): bool
    {
        return self::identMode() && self::fromRequest($claim) && AccessState::sourceOf($claim) === AccessState::IDENT && $claim->actor === RoleClaim::PERSON
            && $claim->organizationId === strtolower($organizationId) && ! AccessState::isStale($claim->organizationId)
            && AccessState::versionMatches($claim);
    }

    /**
     * Zuweisungen der angemeldeten Person aus dem geprüften Claim dieser Anfrage, für Schritte an lokalen Zuweisungen in
     * einer Sitzung über Ident (MX11): nur Person, gleiche Organisation, Stand aktuell, Version passend, nicht geerbt und
     * nicht delegiert, angemeldet mit zweitem Faktor. Der Claim muss zu einer Kennung gehören, die mit dem handelnden Konto verknüpft ist. Leer heisst:
     * keine Befugnis. Es wird nichts gespeichert (MX12).
     *
     * @return array<string, Assignment> ID der Zuweisung in Ident → Zuweisung, mit der ID der Organisation im Modul
     */
    public static function assignments(string $organizationId, string $account): array
    {
        $claim = app()->bound('request') ? request()->attributes->get(AccessGates::ROLE_CLAIM) : null;
        if (! $claim instanceof RoleClaim || ! $claim->secondFactor || Federation::currentAccount() !== $account
            || ! self::usable($claim, IdentTransitions::identOrganization($organizationId))
            || ! in_array($claim->subject, IdentAccounts::of($account)['subjects'], true)) {
            return [];
        }
        $assignments = [];
        foreach (AccessState::allowed($claim) as $entry) {
            if ($entry->origin === ClaimEntry::MODULE || $entry->scopesByReference || $entry->inherited || $entry->delegated || $entry->delegatedFrom !== null) {
                continue;
            }
            $scopes = $entry->scopes;
            if (isset($scopes['organization'])) {
                if (strtolower($scopes['organization']) !== $claim->organizationId) {
                    continue;
                }
                $scopes['organization'] = strtolower($organizationId);
            }
            $assignments[$entry->assignment] = new Assignment(Assignment::PERSON, $account, strtolower($organizationId), $entry->sourceRole, [], $scopes,
                new DateTimeImmutable('@0'), $entry->validUntil);
        }

        return $assignments;
    }

    /**
     * Eintrag, über den der Claim ein Recht der Rechteverwaltung für die ganze Organisation gibt; null, wenn keiner.
     */
    public static function templateEntry(RoleClaim $claim, string $right): ?ClaimEntry
    {
        foreach (self::wholeOrganization($claim) as $entry) {
            if (AccessAdministration::grants($entry->sourceRole, $right)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Eintrag als Schulpräsidium (EA5, E26): Quellrolle `board.president`, ganze Organisation, nicht geerbt, nicht
     * delegiert, mit `access.approvals.approve` nach der Vorlage.
     */
    public static function president(RoleClaim $claim): ?ClaimEntry
    {
        foreach (self::wholeOrganization($claim) as $entry) {
            if ($entry->sourceRole === Assignments::PRESIDENT && AccessAdministration::grants($entry->sourceRole, AccessAdministration::APPROVALS_APPROVE)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Darf das Schulpräsidium bestätigen? Fragt Ident nach der Besetzung (IA8) in einem Schritt mit der Bestätigung,
     * mit eigenem Einmalwert; die Antwort wird nicht gespeichert. Gibt {@see ONE} zurück, wenn genau eine Person
     * die Rollen bzw. das Recht hat und in 30 Tagen niemand sie verloren hat; sonst den Grund (`none`, `many`,
     * {@see WITHDRAWN}, {@see UNAVAILABLE}). Im Zweifel geschlossen.
     *
     * @param  array{roles: list<string>}|array{rights: list<string>}  $what
     */
    public static function staffing(string $organizationId, array $what): string
    {
        if (! IdentAccessClient::configured()) {
            return self::UNAVAILABLE;
        }
        try {
            $answer = IdentAccessClient::staffing($organizationId, $what, JWT::urlsafeB64Encode(random_bytes(24)));
        } catch (Throwable $e) {
            // nur die Meldungen des eigenen Clients sind frei von IDs; alles andere nur als Art
            Log::warning('eduksx.access.staffing_failed', ['reason' => $e instanceof IdentAccessFailed ? $e->getMessage() : class_basename($e)]);

            return self::UNAVAILABLE;
        }
        if ($answer['level'] !== self::ONE) {
            return $answer['level'];
        }

        return $answer['withdrawn_30d'] ? self::WITHDRAWN : self::ONE;
    }

    /**
     * Hat die Person, die einen Antrag mit diesem Merker gestellt hat, das Recht noch (HI8, P3)? Nein, wenn Konto,
     * Zuweisung oder Quellrolle im Sperrstand gesperrt sind, die Konfigurationsversion gewechselt hat, die Zuweisung
     * abgelaufen oder der Stand veraltet ist. Im Zweifel nein.
     *
     * @param  array<array-key, mixed>  $mark  {@see mark()}
     */
    public static function stillHolds(string $organizationId, string $subject, array $mark): bool
    {
        $assignment = $mark['assignment'] ?? null;
        $role = $mark['role'] ?? null;
        $version = $mark['version'] ?? null;
        $until = $mark['until'] ?? null;
        if (! is_string($assignment) || ! is_string($role) || ! is_string($version) || ($until !== null && ! is_string($until))) {
            return false;
        }
        if (AccessState::isStale($organizationId) || AccessState::configurationVersion($organizationId) !== $version) {
            return false;
        }
        if ($until !== null && CarbonImmutable::parse($until) <= CarbonImmutable::now('UTC')) {
            return false;
        }

        return ! AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $subject)
            && ! AccessState::isBlocked($organizationId, AccessState::ASSIGNMENT, $assignment, AccessState::IDENT)
            && ! AccessState::isBlocked($organizationId, AccessState::ROLE, $role, AccessState::IDENT);
    }

    /**
     * Merker für einen offenen Antrag (HI8, P3): Zuweisung, Quellrolle, Version und Ablauf, nur aus dem Claim, nie
     * angezeigt und mit dem Entscheid geleert.
     *
     * @return array{assignment: string, role: string, version: string, until: string|null}
     */
    public static function mark(RoleClaim $claim, ClaimEntry $entry): array
    {
        return [
            'assignment' => $entry->assignment, 'role' => $entry->sourceRole, 'version' => $claim->version,
            'until' => $entry->validUntil?->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Stabile Referenz für Protokoll und Akteur: eine UUID in Kleinschrift als Akteur, jede andere Kennung zeichengenau
     * nur in den Angaben (`by`).
     */
    public static function uuidOrNull(string $subject): ?string
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $subject) === 1 ? $subject : null;
    }

    /** @return list<ClaimEntry> */
    private static function wholeOrganization(RoleClaim $claim): array
    {
        return array_values(array_filter(AccessState::allowed($claim), fn (ClaimEntry $entry): bool => ! $entry->inherited && ! $entry->delegated
            && $entry->delegatedFrom === null && ! $entry->scopesByReference && count($entry->scopes) === 1
            && strtolower($entry->scopes['organization'] ?? '') === $claim->organizationId));
    }
}
