<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use EduKSX\Core\Spec\Schemas;
use Exception;

/**
 * Liest und prüft den Claim `eduksx_platform` (docs/KONZEPT-ROLLEN.md «Plattformkontext», R45, E61; Schema
 * `spec/v2/oidc-claims`; #148): die Rollen des Plattformbetriebs für das eigene Modul. Eigener Kontext, getrennt vom
 * Claim `eduksx_roles`: keine Organisation, keine Geltungsbereiche. Er gilt nie für Rechte einer Organisation, und
 * {@see RoleClaim} gilt nie für Rechte der Plattform.
 *
 *     $claim = PlatformClaim::read($claims, 'registry', audience: 'registry');
 *     AccessCheck::decidePlatform($claim, 'tenants.manage')->allowed;
 *
 * **Voraussetzung:** Signatur und Aussteller des Tokens sind bereits geprüft (OIDC-Baustein, #162). Geprüft werden
 * Form, Empfänger, Zeit und Laufzeit wie bei {@see RoleClaim}, dazu: nur Einträge des eigenen Moduls (E22), jeder
 * Eintrag befristet auf höchstens 12 Monate ab jetzt (E41), dieselbe Art des Akteurs wie in `eduksx_roles` (F10), keine Gäste (E64). Ein Token ohne diesen Claim wird abgewiesen (R34). Der Claim ersetzt nicht die Prüfung
 * gegen den Sperrstand der Plattform (E62).
 *
 * @experimental
 */
final readonly class PlatformClaim
{
    /** Null-UUID: Schlüssel des Sperrstands der Plattform ({@see AccessState::PLATFORM}); nie eine Organisation (F9). */
    public const STATE_KEY = '00000000-0000-0000-0000-000000000000';

    /** Längste Restlaufzeit einer Plattformrolle in Sekunden: 12 Monate (E41), als 366 Tage gerechnet. */
    public const MAX_VALIDITY = 366 * 86400;

    /**
     * @param  string  $subject  `sub` des Tokens
     * @param  string  $version  Freigegebene Version der Berechtigungskonfiguration der Plattform (R30)
     * @param  DateTimeImmutable  $expiresAt  Ablauf des Tokens
     * @param  list<PlatformEntry>  $entries  Einträge des eigenen Moduls, wie im Claim
     * @param  string|null  $sessionId  Sitzungs-ID (`sid`)
     * @param  int|null  $authenticatedAt  Zeitpunkt der Anmeldung (`auth_time`)
     * @param  bool  $secondFactor  true: Anmeldung mit zweitem Faktor (`amr` enthält `mfa`, #402)
     * @param  string  $actor  Art des Akteurs aus dem Token: `person` oder `service` (E60, E64)
     * @param  string  $source  Quelle der Zuweisungen wie bei {@see RoleClaim}
     */
    private function __construct(
        public string $subject,
        public string $version,
        public DateTimeImmutable $expiresAt,
        public array $entries,
        public ?string $sessionId,
        public ?int $authenticatedAt,
        public bool $secondFactor,
        public string $actor,
        public string $source = AccessState::IDENT,
    ) {}

    /** Step-up (R7) wie bei {@see RoleClaim::hasFreshSecondFactor()}: aus dem geprüften Token, nie vom Modul. */
    public function hasFreshSecondFactor(?DateTimeInterface $now = null): bool
    {
        if (! $this->secondFactor || $this->authenticatedAt === null) {
            return false;
        }
        $age = ($now ?? new DateTimeImmutable)->getTimestamp() - $this->authenticatedAt;

        return $age >= -RoleClaim::CLOCK_SKEW && $age <= RoleClaim::STEP_UP_MAX_AGE;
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
     * @param  string  $audience  Erwarteter Empfänger (`aud`), in der Regel die Client-ID des Moduls
     *
     * @throws InvalidRoleClaim
     */
    public static function read(mixed $claims, string $module, string $audience, ?DateTimeInterface $now = null): self
    {
        $now = DateTimeImmutable::createFromInterface($now ?? new DateTimeImmutable)->setTimezone(new DateTimeZone('UTC'));
        $form = $claims;
        if (is_array($form) && ($form['iss'] ?? null) === LocalClaim::ISSUER && ($form['eduksx_platform']['actor'] ?? null) === RoleClaim::SERVICE) {
            // Servicekonten des Moduls behalten ihre Plattformrolle (Architektur DT6); das Schema kennt nur noch Dienste mit
            // Token von Ident, die Scopes statt Rollen tragen (DT1). Die übrige Form ist dieselbe wie bei einer Person
            $form['eduksx_platform']['actor'] = RoleClaim::PERSON;
        }
        $errors = is_array($form) || is_object($form) ? Schemas::errors('oidc-claims', $form, 'v2') : ['/: Objekt erwartet.'];
        if ($errors !== []) {
            throw new InvalidRoleClaim(['Form nach spec/v2/oidc-claims verletzt:', ...$errors]);
        }
        /** @var array{iss?: string, sub: string, aud: string|list<string>, exp: int, iat: int, sid?: string, auth_time?: int, amr?: list<string>, eduksx_roles?: array{actor: string}, eduksx_platform?: array{version: string, actor: string, modules: array<string, list<array{role: string, assignment: string, valid_from?: string, valid_until: string}>>}} $data */
        $data = json_decode((string) json_encode($claims), true, flags: JSON_THROW_ON_ERROR);
        if (! isset($data['eduksx_platform'])) {
            throw new InvalidRoleClaim(['Das Token trägt keine Rollen der Plattform (eduksx_platform, E61).']);
        }

        $reasons = RoleClaim::tokenProblems($data, $audience, $now);
        $platform = $data['eduksx_platform'];
        foreach (array_keys($platform['modules']) as $key) {
            $key = (string) $key;
            if ($key !== $module) {
                $reasons[] = "Claim enthält Einträge eines anderen Moduls «{$key}» (E22).";
            }
        }
        $entries = [];
        foreach ($platform['modules'][$module] ?? [] as $entry) {
            try {
                $validUntil = new DateTimeImmutable($entry['valid_until']);
            } catch (Exception) {
                $reasons[] = "Zuweisung «{$entry['assignment']}»: Ablauf (valid_until) ist kein Zeitpunkt.";

                continue;
            }
            if ($validUntil->getTimestamp() - $now->getTimestamp() > self::MAX_VALIDITY) {
                $reasons[] = "Zuweisung «{$entry['assignment']}»: Plattformrollen gelten höchstens 12 Monate (E41).";
            }
            $entries[] = new PlatformEntry($entry['role'], $entry['assignment'], $validUntil, HeldFor::parse($entry['valid_from'] ?? null));
        }
        if (isset($data['eduksx_roles']) && $data['eduksx_roles']['actor'] !== $platform['actor']) {
            $reasons[] = 'Die Art des Akteurs ist in beiden Claims des Tokens verschieden (F10).';
        }
        if (! in_array($platform['actor'], [RoleClaim::PERSON, RoleClaim::SERVICE], true)) {
            $reasons[] = 'Im Plattformkontext erhalten nur Personen und Servicekonten Rechte, keine Gäste (E64).';
        }
        if ($reasons !== []) {
            throw new InvalidRoleClaim($reasons);
        }

        return new self($data['sub'], $platform['version'], (new DateTimeImmutable('@'.$data['exp']))->setTimezone(new DateTimeZone('UTC')), $entries, $data['sid'] ?? null, $data['auth_time'] ?? null, in_array('mfa', $data['amr'] ?? [], true), $platform['actor'], ($data['iss'] ?? null) === LocalClaim::ISSUER ? AccessState::LOCAL : AccessState::IDENT);
    }

    /**
     * Einträge, die zum Zeitpunkt gelten: keine nach Ablauf des Tokens, keine abgelaufenen Zuweisungen.
     *
     * @return list<PlatformEntry>
     */
    public function entriesAt(DateTimeInterface $now): array
    {
        if ($now >= $this->expiresAt) {
            return [];
        }

        return array_values(array_filter($this->entries, fn (PlatformEntry $entry): bool => $entry->validAt($now)));
    }
}
