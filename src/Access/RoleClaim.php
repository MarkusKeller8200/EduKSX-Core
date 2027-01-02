<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use EduKSX\Core\Spec\Schemas;
use Exception;

/**
 * Liest und prüft den Claim `eduksx_roles` nach Schema 2 (docs/KONZEPT-ROLLEN.md «Claim und Entzug», Etappe 2a, #148;
 * Schema `spec/v2/oidc-claims`). Ident stellt ihn aus, der lokale Baustein ohne Ident liefert dieselbe Struktur (R44).
 *
 *     $claim = RoleClaim::read($claims, 'registry', $organizationId, audience: 'registry');
 *     foreach ($claim->entriesAt(now()) as $entry) { … $entry->role, $entry->scopes, $entry->inherited … }
 *
 * **Voraussetzung:** Signatur und Aussteller des Tokens sind bereits geprüft (OIDC-Baustein, #162). Diese Klasse
 * prüft, was danach kommt, und weist im Zweifel ab (R34):
 *
 * - Form nach Schema (unbekannte Felder, leere oder unbekannte Geltungsbereiche, Rollenliste aus Version 1)
 * - Empfänger (`aud`), Zeit (`exp`, `iat`) und Laufzeit des Tokens (höchstens 5 Minuten, R18)
 * - Zielorganisation: genau die angefragte, nie eine andere (R22, E23)
 * - Modul: nur Einträge des eigenen Moduls (E22)
 * - Geltungsbereiche `pupil` und `relation` stehen nie im Token (E45)
 * - Trägt das Token auch `eduksx_platform`, nennen beide Claims dieselbe Art des Akteurs (F10)
 * - Zusatzrollen ({@see SupplementaryRoles}) nur im lokalen Claim einer Person, nie aus Ident (E133)
 * - Quellrolle mit gültigem Schlüssel (R20); abgelaufene Einträge zählen nicht (Ablauf exklusiv)
 *
 * - Im Modul vergebene Rollen (`origin` = `module`, #509): ohne Quellrolle, nie geerbt oder delegiert, nur für Personen
 *
 * Im Modul ausgesetzte Rollen ({@see $suspended}, Architektur VM21) sind nie Einträge und geben kein Recht. Sie dienen nur der
 * Rechteübersicht der Person ({@see RightsOverview}): nicht speichern, protokollieren, exportieren oder auswerten.
 *
 * Der Claim ersetzt nicht die Prüfung gegen den Sperr- und Sicherheitsversionsstand (R38); sie folgt beim Zugriff.
 *
 * @experimental
 */
final readonly class RoleClaim
{
    /** Längste Laufzeit eines Tokens in Sekunden (R18). */
    public const MAX_LIFETIME = 300;

    public const PERSON = 'person';

    public const GUEST = 'guest';

    public const SERVICE = 'service';

    /** Höchstalter der Anmeldung mit zweitem Faktor für Step-up in Sekunden (R7, API-Guideline C1). */
    public const STEP_UP_MAX_AGE = 900;

    /** Zulässige Abweichung der Uhren in Sekunden für `iat`. */
    public const CLOCK_SKEW = 60;

    /**
     * @param  string  $subject  `sub` des Tokens
     * @param  string  $organizationId  Zielorganisation
     * @param  string  $version  Freigegebene Version der Berechtigungskonfiguration (R30)
     * @param  DateTimeImmutable  $expiresAt  Ablauf des Tokens
     * @param  list<ClaimEntry>  $entries  Einträge des eigenen Moduls, wie im Claim (auch befristete)
     * @param  string|null  $sessionId  Sitzungs-ID (`sid`); bei Gästen die ID der Gastsitzung (E56)
     * @param  int|null  $authenticatedAt  Zeitpunkt der Anmeldung (`auth_time`)
     * @param  bool  $secondFactor  true: Anmeldung mit zweitem Faktor (`amr` enthält `mfa`, #402)
     * @param  string  $actor  Art des Akteurs aus dem Token: `person`, `guest` oder `service` (E60)
     * @param  string  $source  Quelle der Zuweisungen: {@see AccessState::LOCAL} oder {@see AccessState::IDENT}, aus dem Aussteller des Tokens (MX2)
     * @param  list<array{role: string, since: string, until: string}>  $suspended  im Modul ausgesetzte Rollen der Person, Tage als `JJJJ-MM-TT`
     */
    private function __construct(
        public string $subject,
        public string $organizationId,
        public string $version,
        public DateTimeImmutable $expiresAt,
        public array $entries,
        public ?string $sessionId = null,
        public ?int $authenticatedAt = null,
        public bool $secondFactor = false,
        public string $actor = self::PERSON,
        public string $source = AccessState::IDENT,
        #[\SensitiveParameter] public array $suspended = [],
    ) {}

    /**
     * Step-up (R7): Wurde der zweite Faktor frisch bestätigt – Anmeldung mit zweitem Faktor, höchstens
     * {@see STEP_UP_MAX_AGE} Sekunden alt? Die Angabe stammt aus dem geprüften Token, nie vom Modul.
     */
    public function hasFreshSecondFactor(?DateTimeInterface $now = null): bool
    {
        if (! $this->secondFactor || $this->authenticatedAt === null) {
            return false;
        }
        $age = ($now ?? new DateTimeImmutable)->getTimestamp() - $this->authenticatedAt;

        return $age >= -self::CLOCK_SKEW && $age <= self::STEP_UP_MAX_AGE;
    }

    /**
     * Wartefrist der zweiten Person (MX22; #485): Beruht dieser Entscheid auf einer Zuweisung, die seit mindestens `$days` vollen
     * Tagen gilt (1 bis 29)? `$decision` ist der Entscheid zu diesem Claim über das Recht zur Freigabe. Fehlt der Tag im Token: nein.
     */
    public function heldFor(AccessDecision $decision, int $days, ?DateTimeInterface $now = null): bool
    {
        return HeldFor::decision($this->entriesAt($now ?? CarbonImmutable::now()), $decision, $days, $now ?? CarbonImmutable::now());
    }

    /**
     * @param  mixed  $claims  Claims eines bereits verifizierten Tokens (Array oder Objekt)
     * @param  string  $module  Schlüssel des eigenen Moduls
     * @param  string  $organizationId  Zielorganisation der laufenden Anfrage
     * @param  string  $audience  Erwarteter Empfänger (`aud`), in der Regel die Client-ID des Moduls
     *
     * @throws InvalidRoleClaim
     */
    public static function read(mixed $claims, string $module, string $organizationId, string $audience, ?DateTimeInterface $now = null): self
    {
        $now = DateTimeImmutable::createFromInterface($now ?? new DateTimeImmutable)->setTimezone(new DateTimeZone('UTC'));
        $errors = is_array($claims) || is_object($claims) ? Schemas::errors('oidc-claims', $claims, 'v2') : ['/: Objekt erwartet.'];
        if ($errors !== []) {
            throw new InvalidRoleClaim(['Form nach spec/v2/oidc-claims verletzt:', ...$errors]);
        }
        /** @var array{iss?: string, sub: string, aud: string|list<string>, exp: int, iat: int, sid?: string, auth_time?: int, amr?: list<string>, eduksx_platform?: array{actor: string}, eduksx_roles?: array{organization_id: string, version: string, actor: string, modules: array<string, list<array{role: string, scopes?: array<string, string>, scopes_by_reference?: true, inherited: bool, assignment: string, origin?: string, source_role?: string, valid_from?: string, valid_until?: string, delegated?: bool, delegated_from?: string}>>, suspended?: list<array{role: string, since: string, until: string}>}} $data */
        $data = json_decode((string) json_encode($claims), true, flags: JSON_THROW_ON_ERROR);

        if (! isset($data['eduksx_roles'])) {
            // ein Token nur mit Plattformrollen (E63) gibt in einer Organisation nichts frei
            throw new InvalidRoleClaim(['Das Token trägt keine Rollen einer Organisation (eduksx_roles, E63).']);
        }

        $reasons = self::tokenProblems($data, $audience, $now);
        $roles = $data['eduksx_roles'];
        if ($organizationId === '' || strtolower($roles['organization_id']) !== strtolower($organizationId)) {
            $reasons[] = 'Claim gilt für eine andere Organisation (R22).';
        }
        if (strtolower($roles['organization_id']) === PlatformClaim::STATE_KEY) {
            $reasons[] = 'Die Null-UUID ist keine Organisation (F9).';
        }
        if (isset($data['eduksx_platform']) && $data['eduksx_platform']['actor'] !== $roles['actor']) {
            $reasons[] = 'Die Art des Akteurs ist in beiden Claims des Tokens verschieden (F10).';
        }
        foreach (array_keys($roles['modules']) as $key) {
            $key = (string) $key;
            if ($key !== $module) {
                $reasons[] = "Claim enthält Einträge eines anderen Moduls «{$key}» (E22).";
            }
        }

        $entries = [];
        foreach ($roles['modules'][$module] ?? [] as $entry) {
            $origin = $entry['origin'] ?? ClaimEntry::FUNCTION;
            if ($origin === ClaimEntry::MODULE && ($roles['actor'] !== self::PERSON || $entry['inherited'] || ($entry['delegated'] ?? false) || ! isset($entry['valid_until']))) {
                $reasons[] = "Zuweisung «{$entry['assignment']}»: im Modul vergeben nur an Personen, befristet, nicht geerbt und nicht delegiert (VM20).";
            }
            $scopes = $entry['scopes'] ?? [];   // fehlt nur mit scopes_by_reference (Schema)
            foreach (array_keys($scopes) as $type) {
                $type = (string) $type;
                if (! ScopeTypes::has($type)) {
                    $reasons[] = "Zuweisung «{$entry['assignment']}»: unbekannter Geltungsbereich «{$type}» (E34).";
                } elseif (! ScopeTypes::allowedInToken($type)) {
                    $reasons[] = "Zuweisung «{$entry['assignment']}»: Geltungsbereich «{$type}» steht nie im Token (E45).";
                }
            }
            if ($origin !== ClaimEntry::MODULE && RoleCatalog::keyProblems($entry['source_role'] ?? '') !== []) {
                $reasons[] = "Zuweisung «{$entry['assignment']}»: Quellrolle «".($entry['source_role'] ?? '').'» ist kein gültiger Schlüssel (R20).';
            }
            $sourceRole = $entry['source_role'] ?? null;
            if (SupplementaryRoles::is($sourceRole) && (($data['iss'] ?? null) !== LocalClaim::ISSUER || $roles['actor'] !== self::PERSON)) {
                $reasons[] = "Zuweisung «{$entry['assignment']}»: Die Zusatzrolle «{$sourceRole}» gilt nur als lokale Zuweisung an eine Person, nie aus Ident (E133).";
            }
            try {
                $validUntil = isset($entry['valid_until']) ? new DateTimeImmutable($entry['valid_until']) : null;
            } catch (Exception) {
                $reasons[] = "Zuweisung «{$entry['assignment']}»: Ablauf (valid_until) ist kein Zeitpunkt.";

                continue;
            }
            $entries[] = new ClaimEntry(
                role: $entry['role'],
                scopes: $scopes,
                inherited: $entry['inherited'],
                assignment: $entry['assignment'],
                sourceRole: $origin === ClaimEntry::MODULE ? '' : (string) ($entry['source_role'] ?? ''),
                validUntil: $validUntil,
                delegated: $entry['delegated'] ?? false,
                delegatedFrom: $entry['delegated_from'] ?? null,
                validFrom: HeldFor::parse($entry['valid_from'] ?? null),
                origin: $origin,
                scopesByReference: isset($entry['scopes_by_reference']),
            );
        }
        if ($roles['actor'] === self::GUEST && ! isset($data['sid'])) {
            $reasons[] = 'Ein Gast braucht die ID der Gastsitzung (sid), sonst lässt sich der Zugang nicht sperren (E56, E60).';
        }
        if ($reasons !== []) {
            throw new InvalidRoleClaim($reasons);
        }

        return new self($data['sub'], strtolower($roles['organization_id']), $roles['version'], (new DateTimeImmutable('@'.$data['exp']))->setTimezone(new DateTimeZone('UTC')), $entries, $data['sid'] ?? null, $data['auth_time'] ?? null, in_array('mfa', $data['amr'] ?? [], true), $roles['actor'], ($data['iss'] ?? null) === LocalClaim::ISSUER ? AccessState::LOCAL : AccessState::IDENT,
            $roles['actor'] === self::PERSON ? self::suspended($roles['suspended'] ?? [], $entries) : []);
    }

    /**
     * Ausgesetzte Rollen ohne jene, die das Token zugleich als Eintrag führt: Dann gilt der Eintrag (VM21). Den Widerspruch
     * meldet {@see IdentClaims}.
     *
     * @param  list<array{role: string, since: string, until: string}>  $suspended
     * @param  list<ClaimEntry>  $entries
     * @return list<array{role: string, since: string, until: string}>
     */
    private static function suspended(#[\SensitiveParameter] array $suspended, array $entries): array
    {
        $held = array_map(fn (ClaimEntry $entry): string => $entry->role, $entries);

        return array_values(array_filter($suspended, fn (array $each): bool => ! in_array($each['role'], $held, true)));
    }

    /**
     * Prüfungen am Token, die für beide Claims gelten ({@see PlatformClaim}): Empfänger, Zeit und Laufzeit (R18).
     *
     * @internal
     *
     * @param  array{aud: string|list<string>, exp: int, iat: int}  $data
     * @return list<string>
     */
    public static function tokenProblems(array $data, string $audience, DateTimeInterface $now): array
    {
        $reasons = [];
        if (! in_array($audience, (array) $data['aud'], true)) {
            $reasons[] = 'Empfänger (aud) passt nicht zum Modul.';
        }
        $timestamp = $now->getTimestamp();
        if ($data['exp'] <= $timestamp) {
            $reasons[] = 'Token abgelaufen (exp).';
        }
        if ($data['iat'] > $timestamp + self::CLOCK_SKEW) {
            $reasons[] = 'Token in der Zukunft ausgestellt (iat).';
        }
        if ($data['exp'] - $data['iat'] > self::MAX_LIFETIME) {
            $reasons[] = 'Token gilt länger als 5 Minuten (R18).';
        }

        return $reasons;
    }

    /**
     * Einträge, die zum Zeitpunkt gelten: keine nach Ablauf des Tokens, keine abgelaufenen Zuweisungen. Auch bei länger
     * laufenden Vorgängen (Export, Auftrag) vor jeder weiteren Ausgabe neu abfragen.
     *
     * @return list<ClaimEntry>
     */
    public function entriesAt(DateTimeInterface $now): array
    {
        if ($now >= $this->expiresAt) {
            return [];
        }

        return array_values(array_filter($this->entries, fn (ClaimEntry $entry): bool => $entry->validAt($now)));
    }
}
