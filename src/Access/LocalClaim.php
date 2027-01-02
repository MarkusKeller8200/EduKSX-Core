<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Module;
use EduKSX\Core\Spec\Schemas;
use LogicException;

/**
 * Lokaler Claim für Module ohne Ident (docs/KONZEPT-ROLLEN.md «Mit und ohne Ident», «Abgrenzung Ident und Core»,
 * R44; Etappe 2b, #156): Der Core stellt aus den lokalen Zuweisungen dieselbe Struktur aus, die sonst Ident liefert,
 * und liest sie mit demselben Code ({@see RoleClaim::read()}). Die Zugriffsprüfung unterscheidet nicht, woher der
 * Claim kommt: gleiche Eingaben, gleiche Entscheide.
 *
 *     $claim = LocalClaim::forAccount($organizationId, $konto);                 // Person aus ihren Zuweisungen
 *     $claim = LocalClaim::forAccount($organizationId, $konto, $zweiterFaktorUm); // mit frischem zweitem Faktor
 *     AccessCheck::decide($claim, new AccessRequest('pupils.read', $organizationId, ['class' => 'class-3a']));
 *
 * Regeln:
 *
 * - Nur was jetzt gilt: genehmigt, nicht gesperrt, innerhalb der Gültigkeit ({@see Assignments::effective()}).
 * - Modulrollen aus der Zuordnung des Manifests (`function_roles`): die der zugewiesenen Rolle direkt, die ihrer
 *   Elternrollen als geerbt (R2, R27); hat die Organisation eine Anpassung veröffentlicht ({@see RoleMappings}),
 *   gilt diese. Eigene Rollen der Schule ({@see CustomRoles}) erben über ihre Elternkette.
 * - Der Claim gilt höchstens 5 Minuten (R18) und wird bei jeder Anfrage neu ausgestellt; er wird nie gespeichert.
 * - Zuweisungen mit Geltungsbereichen, die nie im Token stehen (`pupil`, `relation`, E45), und Servicekonten
 *   stellt der lokale Baustein noch nicht aus: Sie geben lokal nichts frei.
 * - Den Zeitpunkt des zweiten Faktors übergibt die lokale Anmeldung des Moduls; ohne Angabe gibt es kein Step-up.
 *
 * Gäste (Zugang ohne Konto, Etappe 5): forGuest() stellt den Claim einer Gastsitzung aus; ob die Sitzung gilt,
 * prüft der Baustein der Gastzugänge unmittelbar davor.
 *
 * Nur im lokalen Betrieb (`eduksx.access_state.local`); mit Ident kommt der Claim aus dem Token.
 *
 * @experimental
 */
final class LocalClaim
{
    /** Aussteller im lokalen Claim: kein erreichbarer Dienst, nur die Form des Tokens. */
    public const ISSUER = 'https://local.invalid';

    /** Version der Berechtigungskonfiguration, solange lokal keine veröffentlicht ist (Etappe 2c). */
    public const VERSION = 'local';

    /** So viele Tage nennt die Herkunft das Ende einer beendeten Zuweisung (KONZEPT-IDENT IA16). */
    private const ENDED_DAYS = 30;

    /**
     * Claim einer Person aus ihren wirksamen Zuweisungen in dieser Organisation.
     *
     * @param  int|null  $secondFactorAt  Zeitpunkt (Unix) der letzten Bestätigung mit zweitem Faktor in dieser Sitzung
     * @param  string|null  $sessionId  ID der lokalen Sitzung, falls das Modul eine führt
     *
     * @throws InvalidRoleClaim
     */
    public static function forAccount(string $organizationId, string $subject, ?int $secondFactorAt = null, ?string $sessionId = null): RoleClaim
    {
        $entries = [];
        [$mapping, $parents, $cut] = self::lineage($organizationId);
        foreach (Assignments::effective($organizationId, $subject) as $id => $assignment) {
            $entries = [...$entries, ...self::entries((string) $id, $assignment, $mapping, $parents, $cut)];
        }

        return self::issue($organizationId, $subject, RoleClaim::PERSON, $entries, $sessionId, $secondFactorAt);
    }

    /**
     * Claim einer Gastsitzung (E44, E56): Akteur `guest`, gebunden an die Sitzung. Der Aufrufer hat unmittelbar davor
     * geprüft, dass die Sitzung gilt (nicht gesperrt, nicht widerrufen, nicht abgelaufen).
     *
     * @param  string  $sessionId  ID der Gastsitzung; sie ist zugleich das Subjekt
     * @param  string  $accessId  ID des Gastzugangs; steht als Zuweisung im Claim
     * @param  string|null  $functionRole  Funktionsrolle des Zugangs; null gibt nichts frei
     * @param  array<string, string>  $scopes  Geltungsbereiche des Zugangs
     * @param  DateTimeImmutable  $expiresAt  Ende der Sitzung, exklusiv
     *
     * @throws InvalidRoleClaim
     */
    public static function forGuest(string $organizationId, string $sessionId, string $accessId, ?string $functionRole, array $scopes, DateTimeImmutable $expiresAt): RoleClaim
    {
        self::assertLocal();
        $entries = [];
        if ($functionRole !== null && ! SupplementaryRoles::is($functionRole) && RoleCatalog::keyProblems($functionRole) === []) {
            $guest = new Assignment(Assignment::PERSON, $sessionId, $organizationId, $functionRole, [], $scopes, new DateTimeImmutable('@0'), $expiresAt);
            $entries = self::entries($accessId, $guest, ...self::lineage($organizationId));
        }

        return self::issue($organizationId, $sessionId, RoleClaim::GUEST, $entries, $sessionId, null);
    }

    /**
     * Claim der Plattform aus den wirksamen lokalen Plattformrollen des Kontos (E82, E61; Architektur RO9): dieselbe
     * Form wie `eduksx_platform` von Ident, ohne Organisation und ohne Geltungsbereich. Der Claim gilt höchstens fünf
     * Minuten und verlässt den Core nie. Für {@see AccessGates::register()} als `$platformClaimOf`.
     *
     * @param  int|null  $secondFactorAt  Zeitpunkt (Unix) der letzten Bestätigung mit zweitem Faktor in dieser Sitzung;
     *                                    ohne ihn gibt kein Plattformrecht einer Person frei (E65)
     * @param  string|null  $sessionId  ID der lokalen Sitzung, falls das Modul eine führt
     * @param  string  $actor  {@see RoleClaim::PERSON} oder {@see RoleClaim::SERVICE}; Gäste nie (E64)
     *
     * @throws InvalidRoleClaim
     */
    public static function forPlatform(string $subject, ?int $secondFactorAt = null, ?string $sessionId = null, string $actor = RoleClaim::PERSON): PlatformClaim
    {
        self::assertLocal();
        $module = Module::key();
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->startOfSecond()->addSeconds(RoleClaim::MAX_LIFETIME);
        $entries = [];
        foreach (PlatformAssignments::effective($subject) as $entry) {
            if ($entry['actor'] === $actor) {
                // Die feste Rolle der Notfallkonten hat kein Ende (F108 p): Sie gilt je Claim so lange wie er. Für alle anderen
                // bleibt die Grenze von 12 Monaten (E41), PlatformClaim prüft sie
                $validUntil = $entry['fixed'] ? $expiresAt : $entry['valid_until'];
                $entries[] = ['role' => $entry['role'], 'assignment' => $entry['id'], 'valid_from' => HeldFor::day($entry['held_since'], $now),
                    'valid_until' => $validUntil->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
            }
        }
        $claims = [
            'iss' => self::ISSUER,
            'sub' => $subject,
            'aud' => $module,
            'iat' => $now->getTimestamp(),
            'exp' => $expiresAt->getTimestamp(),
            'eduksx_platform' => [
                'version' => AccessState::configurationVersion(AccessState::PLATFORM, AccessState::LOCAL) ?? self::VERSION,
                'actor' => $actor,
                'modules' => [$module => $entries],
            ],
        ];
        if ($sessionId !== null) {
            $claims['sid'] = $sessionId;
        }
        if ($secondFactorAt !== null) {
            $claims['auth_time'] = $secondFactorAt;
            $claims['amr'] = ['mfa'];
        }

        return PlatformClaim::read($claims, $module, $module, $now);
    }

    /**
     * Einträge des Claims aus einer Zuweisung: je Modulrolle der Zuordnung einer, direkt oder geerbt.
     *
     * @param  array<array-key, mixed>  $mapping  Zuordnung Funktionsrolle → Modulrollen (`function_roles` im Manifest)
     * @param  array<array-key, mixed>  $parents  eigene Rollen der Organisation → Elternrolle ({@see CustomRole})
     * @param  list<string>  $cut  Grundrollen, deren Elternrolle noch nicht freigegeben ist ({@see CustomRole::cut()})
     * @return list<array<string, mixed>>
     */
    public static function entries(string $id, Assignment $assignment, array $mapping, array $parents = [], array $cut = []): array
    {
        $role = $assignment->functionRole;
        if ($assignment->actor !== Assignment::PERSON || $role === null || $assignment->scopes === []) {
            return [];
        }
        foreach (array_keys($assignment->scopes) as $type) {
            if (! ScopeTypes::has($type) || ! ScopeTypes::allowedInToken($type)) {
                return [];   // steht nie im Token (E45): lokal noch nicht ausgestellt, gibt nichts frei
            }
        }
        $entries = [];
        $seen = [];
        $sources = CustomRole::sources($role, $parents, $cut);
        foreach ($sources as $source) {
            $moduleRoles = $mapping[$source] ?? [];
            foreach (is_array($moduleRoles) ? $moduleRoles : [] as $moduleRole) {
                if (! is_string($moduleRole) || isset($seen[$moduleRole])) {
                    continue;   // dieselbe Modulrolle direkt und geerbt: der direkte Weg genügt
                }
                $seen[$moduleRole] = true;
                $entry = ['role' => $moduleRole, 'scopes' => $assignment->scopes, 'inherited' => $source !== $role, 'assignment' => $id, 'source_role' => $source];
                if ($assignment->delegatedFrom !== null) {
                    // Delegation: Die Prüfung lässt nur delegierbare Rechte durch und kennt die Quellzuweisung (R36)
                    $entry['delegated'] = true;
                    $entry['delegated_from'] = strtolower($assignment->delegatedFrom);
                }
                if ($assignment->heldSince !== null) {
                    $entry['valid_from'] = HeldFor::day($assignment->heldSince, CarbonImmutable::now('UTC'));
                }
                if ($assignment->validUntil !== null) {
                    $entry['valid_until'] = $assignment->validUntil->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
                }
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Herkunft einer lokalen Zuweisung in der Struktur von `spec/v2/access-assignment` (E53, R27, R44): Funktionsrolle,
     * Geltungsbereiche, Gültigkeit, Zustand, Freigabe, Quellzuweisung einer Delegation und die Modulrollen dieses
     * Moduls mit ihrer Quellrolle. null, wenn es die Zuweisung in dieser Organisation nicht gibt, sie ein Antrag
     * geblieben ist oder einem Servicekonto gehört. Von einer beendeten steht dort 30 Tage lang nur Zustand und Ende (IA16). Ob jemand die Herkunft sehen darf, prüft {@see AccessOrigin}.
     *
     * @return array<string, mixed>|null
     */
    public static function origin(string $organizationId, string $assignmentId): ?array
    {
        self::assertLocal();
        $organizationId = strtolower($organizationId);
        $assignment = Assignments::find($assignmentId);
        $state = Assignments::state($assignmentId);
        if ($assignment === null || $assignment->functionRole === null || strtolower($assignment->organizationId) !== $organizationId
            || ! in_array($state, [Assignments::ACTIVE, Assignments::SUSPENDED, Assignments::REVOKED], true)) {
            return null;
        }
        $id = strtolower($assignmentId);
        $now = CarbonImmutable::now('UTC');
        $utc = fn (DateTimeImmutable $time): string => $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        // beendet: wie Ident nur noch Zustand und Ende, höchstens 30 Tage lang (KONZEPT-IDENT IA16)
        $revoked = $state === Assignments::REVOKED;
        $ended = $revoked ? Assignments::endedAt($id) : ($assignment->validUntil !== null && $assignment->validUntil <= $now ? $assignment->validUntil : null);
        if ($revoked || $ended !== null) {
            return $ended === null || $ended < $now->subDays(self::ENDED_DAYS) ? null
                : ['organization_id' => $organizationId, 'module' => Module::key(), 'assignment' => $id, 'state' => $revoked ? 'revoked' : 'expired', 'ended_at' => $utc($ended)];
        }
        $blocked = $state === Assignments::SUSPENDED
            || AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $assignment->subject)
            || AccessLocks::roleBlocked($organizationId, $assignment->functionRole);
        $origin = [
            'organization_id' => $organizationId,
            'module' => Module::key(),
            'assignment' => $id,
            'actor' => ['type' => RoleClaim::PERSON, 'subject' => $assignment->subject],
            'function_role' => $assignment->functionRole,
            'scopes' => $assignment->scopes,
            'valid_from' => $utc($assignment->validFrom),
            'state' => $blocked ? 'locked' : 'active',
            'configuration_version' => AccessState::configurationVersion($organizationId, AccessState::LOCAL) ?? self::VERSION,
            'security_version' => AccessState::securityVersion($organizationId, AccessState::LOCAL) ?? 0,
            'entries' => array_map(
                fn (array $entry): array => ['role' => $entry['role'], 'inherited' => $entry['inherited'], 'source_role' => $entry['source_role']],
                self::entries($id, $assignment, ...self::lineage($assignment->organizationId)),
            ),
        ];
        if ($assignment->validUntil !== null) {
            $origin['valid_until'] = $utc($assignment->validUntil);
        }
        $approved = Assignments::approvedAt($id);
        if ($approved !== null) {
            $origin['approval'] = ['reference' => $id, 'approved_at' => $utc($approved)];
        }
        if ($assignment->delegatedFrom !== null) {
            $origin['delegated'] = true;
            $origin['delegated_from'] = strtolower($assignment->delegatedFrom);
        }

        return Schemas::errors('access-assignment', $origin, 'v2') === [] ? $origin : null;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     *
     * @throws InvalidRoleClaim
     */
    private static function issue(string $organizationId, string $subject, string $actor, array $entries, ?string $sessionId, ?int $secondFactorAt): RoleClaim
    {
        self::assertLocal();
        $organizationId = strtolower($organizationId);
        $module = Module::key();
        $now = CarbonImmutable::now('UTC');
        $claims = [
            'iss' => self::ISSUER,
            'sub' => $subject,
            'aud' => $module,
            'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + RoleClaim::MAX_LIFETIME,
            // das Schema verlangt einen Namen; lokal steht dort nur die ID, der Claim verlässt den Core nie
            'eduksx_orgs' => [['id' => $organizationId, 'name' => $organizationId]],
            'eduksx_roles' => [
                'organization_id' => $organizationId,
                'version' => AccessState::configurationVersion($organizationId, AccessState::LOCAL) ?? self::VERSION,
                'actor' => $actor,
                'modules' => [$module => $entries],
            ],
        ];
        if ($sessionId !== null) {
            $claims['sid'] = $sessionId;
        }
        if ($secondFactorAt !== null) {
            $claims['auth_time'] = $secondFactorAt;
            $claims['amr'] = ['mfa'];
        }

        return RoleClaim::read($claims, $module, $organizationId, $module, $now);
    }

    /**
     * Was für die Organisation gilt: Zuordnung (Vorlage, überschrieben durch die veröffentlichte Anpassung), eigene
     * Rollen und Grundrollen, über die hinaus noch nichts geerbt wird (Etappe 2c).
     *
     * @internal auch für {@see RoleHandover}
     *
     * @return array{0: array<array-key, mixed>, 1: array<string, string>, 2: list<string>}
     */
    public static function lineage(string $organizationId): array
    {
        $manifest = RoleMappings::manifest($organizationId);
        $mapping = $manifest['function_roles'] ?? null;

        return [is_array($mapping) ? $mapping : [], CustomRole::of($manifest), CustomRole::cut($manifest)];
    }

    private static function assertLocal(): void
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Lokaler Claim: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; sonst kommt der Claim von Ident.');
        }
    }
}
