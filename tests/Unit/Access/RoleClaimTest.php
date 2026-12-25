<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\ClaimEntry;
use EduKSX\Core\Access\InvalidRoleClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Claim `eduksx_roles` nach Schema 2 (docs/KONZEPT-ROLLEN.md «Claim und Entzug»). Jeder Test nennt die Regel, die er
 * belegt (R35). Grundlage sind die Beispiele aus dem Architektur-Repo unter resources/spec/v2/examples/oidc-claims.
 */
final class RoleClaimTest extends TestCase
{
    private const ORGANIZATION = '0193a1b2-0000-7000-8000-00000000a001';

    /** Ausstellung der Beispiele: iat 1797500000, exp 1797500300. */
    private const ISSUED = 1797500000;

    /** @return array<string, mixed> */
    private static function example(string $name = 'zwei-zuweisungen'): array
    {
        return json_decode((string) file_get_contents(Schemas::directory()."/v2/examples/oidc-claims/valid/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function at(int $offset = 10): DateTimeImmutable
    {
        return new DateTimeImmutable('@'.(self::ISSUED + $offset));
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return list<string>
     */
    private function reasons(array $claims, string $module = 'registry', string $organization = self::ORGANIZATION, string $audience = 'registry', int $offset = 10): array
    {
        try {
            RoleClaim::read($claims, $module, $organization, $audience, self::at($offset));
        } catch (InvalidRoleClaim $e) {
            return $e->reasons;
        }
        $this->fail('Der Claim hätte abgewiesen werden müssen.');
    }

    /** R17, R27: Jede Zuweisung bleibt ein eigener Eintrag mit Herkunft; dieselbe Modulrolle kann mehrfach vorkommen. */
    public function test_reads_entries_with_origin(): void
    {
        $claim = RoleClaim::read(self::example(), 'registry', self::ORGANIZATION, 'registry', self::at());

        $this->assertSame('312845729384756201', $claim->subject);
        $this->assertSame(self::ORGANIZATION, $claim->organizationId);
        $this->assertSame('42', $claim->version);
        $this->assertSame(self::ISSUED + 300, $claim->expiresAt->getTimestamp());
        $this->assertCount(4, $claim->entries);
        $this->assertSame(['reader', 'class_teacher', 'reader', 'editor'], array_map(fn (ClaimEntry $e): string => $e->role, $claim->entries));
        $this->assertSame(['a-17', 'a-17', 'a-23', 'a-23'], array_map(fn (ClaimEntry $e): string => $e->assignment, $claim->entries));
        $this->assertTrue($claim->entries[0]->inherited);
        $this->assertFalse($claim->entries[1]->inherited);
        $this->assertSame(['site' => 'site-nord', 'level' => 'cycle-3'], $claim->entries[3]->scopes);
        $this->assertSame('org.pedagogy.cycle3_head', $claim->entries[3]->sourceRole);
        $this->assertNull($claim->entries[2]->validUntil);
        $this->assertFalse($claim->entries[0]->delegated);
        $this->assertNull($claim->sessionId);
    }

    /** E56: Die Sitzungs-ID (`sid`) wird übernommen; bei Gästen ist sie die ID der Gastsitzung. */
    public function test_reads_session_id(): void
    {
        $claims = self::example();
        $claims['sid'] = 's-7';

        $this->assertSame('s-7', RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at())->sessionId);
    }

    /** E38: Ein Eintrag aus einer Delegation ist als solcher erkennbar und nennt die Quellzuweisung. */
    public function test_reads_delegation(): void
    {
        $claim = RoleClaim::read(self::example('delegation'), 'registry', self::ORGANIZATION, 'registry', self::at());

        $this->assertTrue($claim->entries[0]->delegated);
        $this->assertSame('a-17', $claim->entries[0]->delegatedFrom);
        $this->assertSame('2027-02-28T23:00:00+00:00', $claim->entries[0]->validUntil?->format(DATE_ATOM));
    }

    /** R34: Ein Claim ohne Rollen ist gültig und gibt nichts frei. */
    public function test_claim_without_roles_grants_nothing(): void
    {
        $claim = RoleClaim::read(self::example('ohne-rollen'), 'registry', self::ORGANIZATION, 'registry', self::at());

        $this->assertSame([], $claim->entries);
        $this->assertSame([], $claim->entriesAt(self::at()));
    }

    /** R22: Die Organisation wird ohne Rücksicht auf Gross- und Kleinschreibung verglichen und klein geführt. */
    public function test_organization_is_compared_case_insensitive(): void
    {
        $claim = RoleClaim::read(self::example(), 'registry', strtoupper(self::ORGANIZATION), 'registry', self::at());

        $this->assertSame(self::ORGANIZATION, $claim->organizationId);
    }

    /** `aud` darf eine Liste sein; der eigene Empfänger muss darin stehen. */
    public function test_audience_may_be_a_list(): void
    {
        $claims = self::example();
        $claims['aud'] = ['glossary', 'registry'];

        $this->assertCount(4, RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at())->entries);
        $this->assertStringContainsString('aud', implode(' ', $this->reasons($claims, audience: 'connectors')));
    }

    /** R34: Was nicht der Form entspricht, wird abgewiesen – auch etwas, das kein Objekt ist. */
    public function test_rejects_what_does_not_match_the_schema(): void
    {
        foreach (glob(Schemas::directory().'/v2/examples/oidc-claims/invalid/*.json') ?: [] as $file) {
            $claims = json_decode((string) file_get_contents($file), flags: JSON_THROW_ON_ERROR);
            try {
                RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at());
                $this->fail(basename($file).' hätte abgewiesen werden müssen.');
            } catch (InvalidRoleClaim $e) {
                $this->assertStringContainsString('spec/v2/oidc-claims', $e->reasons[0], basename($file));
            }
        }
        foreach (['kein Objekt', 42, null] as $claims) {
            try {
                RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at());
                $this->fail('Kein Objekt hätte abgewiesen werden müssen.');
            } catch (InvalidRoleClaim $e) {
                $this->assertStringContainsString('Claim abgewiesen', $e->getMessage());
            }
        }
    }

    /** Ein Token für einen anderen Empfänger gilt nicht. */
    public function test_rejects_foreign_audience(): void
    {
        $this->assertSame(['Empfänger (aud) passt nicht zum Modul.'], $this->reasons(self::example(), audience: 'glossary'));
    }

    /** R18: Ein abgelaufenes Token gilt nicht; der Ablauf ist exklusiv. */
    public function test_rejects_expired_token(): void
    {
        $this->assertSame(['Token abgelaufen (exp).'], $this->reasons(self::example(), offset: 300));
        $this->assertCount(4, RoleClaim::read(self::example(), 'registry', self::ORGANIZATION, 'registry', self::at(299))->entries);
    }

    /** Ein Token aus der Zukunft gilt nicht; 60 Sekunden Uhrenabweichung sind zulässig. */
    public function test_rejects_token_issued_in_the_future(): void
    {
        $this->assertSame(['Token in der Zukunft ausgestellt (iat).'], $this->reasons(self::example(), offset: -61));
        $this->assertCount(4, RoleClaim::read(self::example(), 'registry', self::ORGANIZATION, 'registry', self::at(-60))->entries);
    }

    /** R18: Ein Token gilt höchstens 5 Minuten. */
    public function test_rejects_token_with_long_lifetime(): void
    {
        $claims = self::example();
        $claims['exp'] = self::ISSUED + 301;

        $this->assertSame(['Token gilt länger als 5 Minuten (R18).'], $this->reasons($claims));
    }

    /** R22, E23: Ein Claim für eine andere Organisation gilt nie, auch nicht bei leerer Zielorganisation. */
    public function test_rejects_other_organization(): void
    {
        $this->assertSame(['Claim gilt für eine andere Organisation (R22).'], $this->reasons(self::example(), organization: '0193a1b2-0000-7000-8000-00000000a002'));
        $this->assertSame(['Claim gilt für eine andere Organisation (R22).'], $this->reasons(self::example(), organization: ''));
    }

    /** E22: Der Claim enthält nur das eigene Modul; Einträge eines anderen Moduls weisen den ganzen Claim ab. */
    public function test_rejects_entries_of_another_module(): void
    {
        $this->assertSame(['Claim enthält Einträge eines anderen Moduls «registry» (E22).'], $this->reasons(self::example(), module: 'glossary', audience: 'registry'));
    }

    /** E45: `pupil` und `relation` stehen nie im Token. */
    public function test_rejects_scopes_that_never_belong_in_a_token(): void
    {
        foreach (['pupil', 'relation'] as $type) {
            $claims = self::example();
            $claims['eduksx_roles']['modules']['registry'][0]['scopes'] = [$type => 'x-1'];

            // seit spec/v2/oidc-claims @ 12400cc weist schon das Schema die Typen ab (E45, E53); die Prüfung im Code bleibt
            // ältere Prüfer-Versionen (niedrigste Abhängigkeiten) melden zusätzlich Folgefehler der übergeordneten Ebenen:
            // massgebend sind die Kopfzeile und die erste Meldung
            $this->assertSame(['Form nach spec/v2/oidc-claims verletzt:',
                "/eduksx_roles/modules/registry/0/scopes: Additional object properties are not allowed: {$type}"], array_slice($this->reasons($claims), 0, 2));
        }
    }

    /** R20: Die Quellrolle muss ein gültiger Schlüssel sein (Katalog oder eigene Rolle mit Präfix `org`). */
    public function test_rejects_invalid_source_role(): void
    {
        $claims = self::example();
        $claims['eduksx_roles']['modules']['registry'][1]['source_role'] = 'pedagogy.gibt_es_nicht';

        $this->assertSame(['Zuweisung «a-17»: Quellrolle «pedagogy.gibt_es_nicht» ist kein gültiger Schlüssel (R20).'], $this->reasons($claims));
    }

    /** R34: Mehrere Verstösse werden zusammen gemeldet (für das Protokoll), der Claim gilt trotzdem nicht. */
    public function test_reports_all_reasons(): void
    {
        $claims = self::example();
        $claims['exp'] = self::ISSUED + 900;

        $this->assertCount(3, $this->reasons($claims, organization: 'andere', audience: 'glossary'));
    }

    /** R18: Abgelaufene Zuweisungen zählen nicht (Ablauf exklusiv); nach Ablauf des Tokens zählt nichts mehr. */
    public function test_entries_at_drops_expired_assignments(): void
    {
        $claims = self::example();
        $claims['eduksx_roles']['modules']['registry'][0]['valid_until'] = gmdate('Y-m-d\TH:i:s\Z', self::ISSUED + 100);
        $claim = RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at());

        $this->assertCount(4, $claim->entriesAt(self::at(99)));
        $this->assertCount(3, $claim->entriesAt(self::at(100)));
        $this->assertCount(3, $claim->entriesAt(self::at(299)));
        $this->assertSame([], $claim->entriesAt(self::at(300)));
    }

    /** Ablauf einer Zuweisung: exklusiv, unbefristet gilt immer. */
    public function test_entry_validity(): void
    {
        $entry = new ClaimEntry('reader', ['class' => 'class-3a'], false, 'a-1', 'pedagogy.teacher', self::at(100));

        $this->assertTrue($entry->validAt(self::at(99)));
        $this->assertFalse($entry->validAt(self::at(100)));
        $this->assertTrue((new ClaimEntry('reader', ['class' => 'class-3a'], false, 'a-1', 'pedagogy.teacher'))->validAt(self::at(100000)));
    }

    /** E60: Die Art des Akteurs steht im Claim; ohne oder mit unbekanntem Wert wird abgewiesen. */
    public function test_reads_actor_and_rejects_unknown(): void
    {
        $this->assertSame(RoleClaim::PERSON, RoleClaim::read(self::example(), 'registry', self::ORGANIZATION, 'registry', self::at())->actor);

        // DT1: Ein Dienst trägt Scopes und keine Rollen; die frühere Form mit direkt zugewiesener Modulrolle gilt nicht mehr
        $service = self::example();
        $service['eduksx_roles']['actor'] = 'service';
        $this->assertNotSame([], $this->reasons($service));
        $this->assertNotSame([], $this->reasons($service + ['scope' => 'registry:pupils.read']), 'Rollen neben Scopes');
        $this->assertNotSame([], $this->reasons(self::example() + ['scope' => 'registry:pupils.read']), 'Person mit Scopes (DT3)');

        foreach (['ohne-akteur', 'unbekannter-akteur'] as $name) {
            $claims = json_decode((string) file_get_contents(Schemas::directory()."/v2/examples/oidc-claims/invalid/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->assertNotSame([], $this->reasons($claims), $name);
        }
    }

    /** MX22, #485: Der Tag im Eintrag beantwortet nur die Wartefrist; ohne Tag, mit künftigem Tag und mit Zeit nie erfüllt. */
    public function test_valid_from_answers_the_waiting_period(): void
    {
        $claims = self::example();
        $today = self::at()->setTimezone(new DateTimeZone('UTC'));
        $held = function (?string $day, int $days = 7) use ($claims): bool {
            foreach ($claims['eduksx_roles']['modules']['registry'] as &$entry) {
                unset($entry['valid_from']);
                $entry += $day !== null ? ['valid_from' => $day] : [];
            }
            unset($entry);

            return RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at())->entries[0]->heldFor($days, self::at());
        };
        $day = fn (int $ago): string => $today->modify("-{$ago} days")->format('Y-m-d');

        $this->assertFalse($held(null), 'Token ohne Tag bleibt gültig, die Frist gilt als nicht erfüllt');
        $this->assertFalse($held($day(-1)));
        $this->assertFalse($held($day(0), 1));
        $this->assertFalse($held($day(7)), 'erst nach sieben vollen Tagen');
        $this->assertTrue($held($day(8)));
        $this->assertTrue($held($day(30), 29));

        $claims['eduksx_roles']['modules']['registry'][0]['valid_from'] = '2026-12-01T00:00:00Z';
        $this->assertNotSame([], $this->reasons($claims), 'nur ein Datum');

        $this->expectException(InvalidArgumentException::class);
        $held($day(8), 30);
    }

    /** E56, E60: Ein Gast ohne Sitzungs-ID liesse sich nicht sperren und wird abgewiesen. */
    public function test_guest_needs_a_session_id(): void
    {
        $guest = self::example();
        $guest['eduksx_roles']['actor'] = 'guest';
        unset($guest['sid']);
        $this->assertStringContainsString('Gastsitzung', implode(' ', $this->reasons($guest)));

        $guest['sid'] = 's-7';
        $claim = RoleClaim::read($guest, 'registry', self::ORGANIZATION, 'registry', self::at());
        $this->assertSame(RoleClaim::GUEST, $claim->actor);
        $this->assertSame('s-7', $claim->sessionId);
    }

    /** VM20: Im Modul vergeben: ohne Quellrolle, befristet, eigener Eintrag. */
    public function test_reads_module_assignment(): void
    {
        $claim = RoleClaim::read(self::example('modulzuweisung'), 'registry', self::ORGANIZATION, 'registry', self::at());

        $this->assertSame([ClaimEntry::FUNCTION, ClaimEntry::MODULE], array_map(fn (ClaimEntry $e): string => $e->origin, $claim->entries));
        $this->assertSame('', $claim->entries[1]->sourceRole);
        $this->assertSame('m-4', $claim->entries[1]->assignment);
        $this->assertSame([], $claim->suspended);
        foreach (['modulzuweisung-gast', 'modulzuweisung-geerbt', 'modulzuweisung-mit-funktionsrolle', 'modulzuweisung-unbefristet'] as $name) {
            $claims = json_decode((string) file_get_contents(Schemas::directory()."/v2/examples/oidc-claims/invalid/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->assertNotSame([], $this->reasons($claims), $name);
        }
    }

    /** VM21: Ausgesetzte Rollen sind nie Einträge; steht eine Rolle in beiden Listen, gilt der Eintrag. */
    public function test_reads_suspended_roles(): void
    {
        $claims = self::example('ausgesetzte-rolle');
        $claim = RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at());
        $this->assertSame(['reader'], array_map(fn (ClaimEntry $e): string => $e->role, $claim->entries));
        $this->assertSame([['role' => 'editor', 'since' => '2026-12-23', 'until' => '2027-01-22']], $claim->suspended);

        $claims['eduksx_roles']['suspended'][] = ['role' => 'reader', 'since' => '2026-12-23', 'until' => '2027-01-22'];
        $claim = RoleClaim::read($claims, 'registry', self::ORGANIZATION, 'registry', self::at());
        $this->assertSame(['editor'], array_column($claim->suspended, 'role'));
        $this->assertCount(1, $claim->entries);
    }
}
