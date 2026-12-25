<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\EmergencyRole;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\RightsOverview;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Service\ServiceCaller;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/** Rechteübersicht der Person (E119, #506; Architektur KONZEPT-ROLLEN §8l RU1 bis RU8). */
final class RightsOverviewTest extends BesideIdentTestCase
{
    /** @var array{type: string, value: string}|null */
    public static ?array $contact = null;

    protected function setUp(): void
    {
        parent::setUp();
        $base = config('eduksx.access.abilities')['terms.read'];
        config([
            'app.timezone' => 'Europe/Zurich',
            'eduksx.access.abilities' => [...config('eduksx.access.abilities'), 'terms.write' => [...$base, 'inheritable' => false, 'label' => 'Begriffe schreiben'],
                'terms.publish' => [...$base, 'step_up' => true, 'protection' => 'privileged', 'label' => 'Begriffe veröffentlichen']],
            'eduksx.access.roles' => [...config('eduksx.access.roles'), 'member' => [], 'editor' => ['terms.read', 'terms.write', 'terms.publish'], 'lead' => ['terms.read', 'terms.publish']],
            'eduksx.access.function_roles' => ['pedagogy.teacher' => ['member', 'reader'], 'ict.pedagogical_support' => ['lead'], 'pedagogy.principal' => ['editor'], 'pupil.student' => ['reader'], 'org_admin' => ['reader']],
            'eduksx.access.access_role' => 'member',
            'eduksx.access.overview_roles' => ['reader', 'editor', 'lead'],
        ]);
        $this->assertSame([], AccessManifest::problems(config('eduksx.access')));
        DB::table('access_states')->update(['released' => json_encode(ReleasedState::of()['roles'])]);
        self::$contact = ['type' => 'email', 'value' => 'rechte@schule.example'];
        RightsOverview::using(new OverviewTexts);
        AccessGates::register(
            fn (Authenticatable $user) => AccessSession::roleClaim(request(), self::ORG, (string) $user->getAuthIdentifier()) ?? AccessSession::roleClaim(request(), self::LED, (string) $user->getAuthIdentifier()),
            fn (Authenticatable $user) => AccessSession::platformClaim(request(), (string) $user->getAuthIdentifier()),
        );
    }

    protected function tearDown(): void
    {
        RightsOverview::using(null);
        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<array{role: string, since: string, until: string}>  $suspended
     */
    private static function identClaim(array $entries, string $actor = 'person', array $suspended = []): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($claims['eduksx_platform']);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => 'sub-1', 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now, 'sid' => 'gast-1'];
        $claims['eduksx_orgs'] = [['id' => self::LED, 'name' => 'Schule Beispiel']];
        $claims['eduksx_roles'] = [...$claims['eduksx_roles'], 'organization_id' => self::LED, 'version' => '1', 'actor' => $actor, 'modules' => ['glossary' => array_map(
            fn (array $entry): array => [...['scopes' => ['organization' => self::LED], 'inherited' => false, 'assignment' => 'i-1'], ...isset($entry['origin']) ? [] : ['source_role' => 'pedagogy.teacher'], ...$entry], $entries)]] + ($suspended === [] ? [] : ['suspended' => $suspended]);

        return RoleClaim::read($claims, 'glossary', self::LED, 'client-1', CarbonImmutable::now());
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<array{role: string, since: string, until: string}>  $suspended
     */
    private function viaIdent(array $entries, string $actor = 'person', array $suspended = []): Request
    {
        $request = $this->signedIn(self::PERSON, 'ident');
        $request->attributes->set(AccessGates::ROLE_CLAIM, self::identClaim($entries, $actor, $suspended));

        return $request;
    }

    /** RU2, RU4, RU5, RU6: Rollen aus Ident mit wirksamen Rechten, Schule, ausgegraute Rollen und Stelle. */
    public function test_session_through_ident(): void
    {
        $this->viaIdent([['role' => 'member'], ['role' => 'reader', 'valid_from' => '2026-12-01', 'valid_until' => '2027-07-31T22:00:00Z']]);

        $this->assertSame([
            'session' => 'full',
            'organization' => ['name' => 'Schule Beispiel'],
            'basic_rights' => ['Eigene Beiträge schreiben'],
            'access_role' => ['name' => 'Mitglied', 'description' => null],
            'roles' => [['name' => 'Lesen', 'description' => 'Liest Begriffe', 'origin' => 'ident', 'valid_from' => null, 'valid_until' => '2027-07-31', 'rights' => ['Begriffe lesen']]],
            'inactive' => [],
            'suspended' => [],
            'available' => [['name' => 'Redaktion', 'description' => null], ['name' => 'Fachleitung', 'description' => 'Betreut ein Fach']],
            'assigned_by' => ['office' => 'ident', 'contact' => ['type' => 'email', 'value' => 'rechte@schule.example']],
        ], RightsOverview::current());
        $this->assertSame([], $this->entries);   // kein Eintrag im Protokoll (RU7)
    }

    /** RU2, FS4: nur freigegebene Rechte; geerbt nur, was vererbbar ist; ein Recht mit zweitem Faktor zählt als wirksam. */
    public function test_only_effective_rights(): void
    {
        $this->viaIdent([['role' => 'editor', 'source_role' => 'pedagogy.principal']]);
        $this->assertSame(['Begriffe lesen', 'Begriffe schreiben', 'Begriffe veröffentlichen'], RightsOverview::current()['roles'][0]['rights']);

        $this->viaIdent([['role' => 'editor', 'inherited' => true, 'source_role' => 'pedagogy.principal']]);
        $this->assertSame(['Begriffe lesen', 'Begriffe veröffentlichen'], RightsOverview::current()['roles'][0]['rights']);

        $released = ManifestRelease::snapshot(config('eduksx.access'));
        unset($released['editor']['terms.publish'], $released['lead']['terms.read'], $released['lead']['terms.publish']);
        DB::table('access_states')->where('organization_id', self::LED)->update(['released' => json_encode($released)]);
        $this->viaIdent([['role' => 'editor', 'source_role' => 'pedagogy.principal']]);
        $overview = RightsOverview::current();
        $this->assertSame(['Begriffe lesen', 'Begriffe schreiben'], $overview['roles'][0]['rights']);
        $this->assertSame(['Lesen'], array_column($overview['available'], 'name'));   // Fachleitung: noch nichts freigegeben
    }

    /** Dieselbe Rolle aus zwei Zuweisungen steht einmal, mit dem späteren Ende. */
    public function test_same_role_once(): void
    {
        $this->viaIdent([['role' => 'reader', 'valid_until' => '2027-01-31T23:00:00Z'], ['role' => 'reader', 'assignment' => 'i-2', 'valid_until' => '2027-07-31T22:00:00Z']]);
        $roles = RightsOverview::current()['roles'];
        $this->assertCount(1, $roles);
        $this->assertSame('2027-07-31', $roles[0]['valid_until']);
    }

    /** RU3: Eine Sperre ist nicht erkennbar, auch nicht daran, dass die Rolle ausgegraut erscheint. */
    public function test_locks_never_show(): void
    {
        $this->viaIdent([['role' => 'reader'], ['role' => 'editor', 'assignment' => 'i-2', 'source_role' => 'pedagogy.principal']]);
        $now = now('UTC')->startOfSecond();
        DB::table('access_state_entries')->insert(['id' => '0193a1b2-0000-7000-8000-00000000b001', 'organization_id' => self::LED, 'source' => 'ident', 'kind' => 'assignment', 'entry_id' => 'i-2',
            'effect' => 'locked', 'security_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $overview = RightsOverview::current();
        $this->assertSame(['Lesen'], array_column($overview['roles'], 'name'));
        $this->assertSame(['Fachleitung'], array_column($overview['available'], 'name'));
        $this->assertStringNotContainsString('gesperrt', (string) json_encode($overview, JSON_UNESCAPED_UNICODE));
    }

    /** RU5: Ausgegraute Rollen und Kontakt nur für Mitarbeitende. */
    #[DataProvider('others')]
    public function test_available_only_for_staff(string $source): void
    {
        $this->viaIdent([['role' => 'reader', 'source_role' => $source]]);
        $overview = RightsOverview::current();
        $this->assertCount(1, $overview['roles']);
        $this->assertSame([], $overview['available']);
        $this->assertNull($overview['assigned_by']);
    }

    /** @return iterable<string, array{string}> */
    public static function others(): iterable
    {
        yield 'Lernende' => ['pupil.student'];
        yield 'Behörde' => ['board.member'];
        yield 'Governance' => ['governance.security_officer'];
        yield 'Organisations-Admin' => ['org_admin'];
    }

    /** Eigene Rollen einer Schule in Ident kennt der Core nur am Schlüssel; der Bereich sagt, ob es Mitarbeitende sind. */
    public function test_custom_role_of_the_school(): void
    {
        $this->viaIdent([['role' => 'reader', 'source_role' => 'org.pedagogy.cycle3_head']]);
        $this->assertCount(2, RightsOverview::current()['available']);
    }

    /** RU3: ruhende, abgelaufene und künftige lokale Rollen getrennt, mit Grund und Datum, ohne Rechte. */
    public function test_inactive_roles(): void
    {
        $rest = self::insert(self::LED, self::PERSON, 'pedagogy.principal');
        $other = self::insert(self::ORG, self::PERSON, 'pedagogy.principal');
        $platform = self::platformRole(self::PERSON, 'moderation');
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->viaIdent([['role' => 'reader']]);

        $overview = RightsOverview::current();
        $this->assertSame(['Lesen'], array_column($overview['roles'], 'name'));
        $this->assertSame([
            ['name' => 'Moderation', 'description' => 'Moderiert', 'reason' => 'linked', 'since' => '2026-12-23', 'valid_from' => '2026-12-01', 'valid_until' => '2027-11-01'],
            ['name' => 'Redaktion', 'description' => null, 'reason' => 'linked', 'since' => '2026-12-23', 'valid_from' => '2026-08-01', 'valid_until' => null],
        ], $overview['inactive']);   // die Zuweisung an der anderen Schule fehlt (RU4)

        DB::table('access_assignments')->where('id', $rest)->update(['dormant_reason' => DormantAssignments::ORGANIZATION]);
        DB::table('access_platform_assignments')->where('id', $platform)->update(['dormant_reason' => DormantAssignments::MODE]);
        $this->assertSame(['transition_ended', 'organization_managed'], array_column(RightsOverview::current()['inactive'], 'reason'));

        // ein Antrag erscheint nicht; eine Sperre ändert an der ruhenden Rolle nichts
        DB::table('access_assignments')->where('id', $rest)->update(['state' => 'requested']);
        DB::table('access_platform_assignments')->where('id', $platform)->update(['state' => 'suspended']);
        $this->assertSame(['Moderation'], array_column(RightsOverview::current()['inactive'], 'name'));
        $this->assertNotNull($other);
    }

    /** RU2, RU3: lokale Sitzung mit Beginn und Ende; abgelaufen und noch nicht gültig stehen getrennt. */
    public function test_local_session(): void
    {
        $this->signedIn(self::PERSON);
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $old = self::insert(self::ORG, self::PERSON, 'ict.pedagogical_support');
        DB::table('access_assignments')->where('id', $old)->update(['valid_until' => '2026-11-30 23:00:00']);
        $next = self::insert(self::ORG, self::PERSON, 'pedagogy.principal');
        DB::table('access_assignments')->where('id', $next)->update(['valid_from' => '2027-01-31 23:00:00']);
        self::platformRole(self::PERSON, 'moderation');

        $overview = RightsOverview::current();
        $this->assertSame('full', $overview['session']);
        $this->assertSame(['name' => 'Eigene Schule'], $overview['organization']);
        $this->assertSame([['Lesen', 'local', '2026-08-01', null], ['Moderation', 'local', '2026-12-01', '2027-11-01']],
            array_map(fn (array $role): array => [$role['name'], $role['origin'], $role['valid_from'], $role['valid_until']], $overview['roles']));
        $this->assertSame(['Moderieren'], $overview['roles'][1]['rights']);
        $this->assertSame([['Redaktion', 'not_yet_valid', null, '2027-02-01', null], ['Fachleitung', 'expired', null, '2026-08-01', '2026-11-30']],
            array_map(fn (array $role): array => [$role['name'], $role['reason'], $role['since'], $role['valid_from'], $role['valid_until']], $overview['inactive']));
        $this->assertSame(['Fachleitung'], array_column($overview['available'], 'name'));
        $this->assertSame('module', $overview['assigned_by']['office'] ?? null);

        // eine gesperrte Rolle fehlt; Ausgegrautes und Abgelaufenes bleiben, sonst wäre die Sperre daran erkennbar
        DB::table('access_assignments')->where('subject', self::PERSON)->update(['state' => 'suspended']);
        $locked = RightsOverview::current();
        $this->assertSame(['Moderation'], array_column($locked['roles'], 'name'));
        $this->assertSame($overview['inactive'], $locked['inactive']);
        $this->assertSame($overview['available'], $locked['available']);
        $this->assertSame($overview['assigned_by'], $locked['assigned_by']);
    }

    /** RU5: Eine gesperrte Funktion zählt für die ausgegrauten Rollen nur, solange sie sonst gälte. */
    public function test_locked_function_counts_only_while_valid(): void
    {
        $this->signedIn(self::PERSON);
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $available = function (array $values) use ($id): array {
            DB::table('access_assignments')->where('id', $id)->update(['state' => 'suspended', 'valid_from' => '2026-08-01 00:00:00', 'valid_until' => null, 'dormant_at' => null, 'dormant_reason' => null, ...$values]);

            return array_column(RightsOverview::current()['available'], 'name');
        };
        $this->assertSame(['Redaktion', 'Fachleitung'], $available([]));
        $this->assertSame(['Redaktion', 'Fachleitung'], $available(['valid_until' => '2027-07-31 22:00:00']));
        $this->assertSame([], $available(['valid_until' => '2026-11-30 23:00:00']));
        $this->assertSame([], $available(['valid_from' => '2027-01-31 23:00:00']));
        $this->assertSame([], $available(['dormant_at' => '2026-12-01 00:00:00', 'dormant_reason' => DormantAssignments::MODE]));
        $this->assertSame([], $available(['function_role' => 'org_admin']));
    }

    /** Dieselbe Rolle aus zwei lokalen Zuweisungen steht einmal: früherer Beginn, spätestes Ende, unbefristet geht vor. */
    public function test_same_local_role_once(): void
    {
        $this->signedIn(self::PERSON);
        $first = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $second = self::insert(self::ORG, self::PERSON, 'org_admin');
        $days = fn (): array => array_map(fn (array $role): array => [$role['name'], $role['valid_from'], $role['valid_until'], $role['rights']], RightsOverview::current()['roles']);
        DB::table('access_assignments')->where('id', $first)->update(['valid_from' => '2026-09-30 22:00:00', 'valid_until' => '2027-07-31 22:00:00']);
        DB::table('access_assignments')->where('id', $second)->update(['valid_from' => '2026-10-31 23:00:00', 'valid_until' => '2027-01-31 23:00:00']);
        $this->assertSame([['Lesen', '2026-10-01', '2027-07-31', ['Begriffe lesen']]], $days());
        DB::table('access_assignments')->where('id', $second)->update(['valid_until' => null]);
        $this->assertSame([['Lesen', '2026-10-01', null, ['Begriffe lesen']]], $days());

        // abgelaufen: einmal, mit dem jüngsten Stand und ohne die Zugangsrolle
        DB::table('access_assignments')->where('id', $first)->update(['valid_until' => '2026-11-15 23:00:00']);
        DB::table('access_assignments')->where('id', $second)->update(['valid_until' => '2026-12-15 23:00:00']);
        $inactive = RightsOverview::current()['inactive'];
        $this->assertSame([['Lesen', 'expired', '2026-11-01', '2026-12-15']], array_map(fn (array $role): array => [$role['name'], $role['reason'], $role['valid_from'], $role['valid_until']], $inactive));
    }

    /** RU3: Auch wenn die einzige Funktion über Ident gesperrt ist, bleiben die ausgegrauten Rollen. */
    public function test_locked_only_function_through_ident(): void
    {
        $this->viaIdent([['role' => 'reader']]);
        $before = RightsOverview::current();
        $now = now('UTC')->startOfSecond();
        DB::table('access_state_entries')->insert(['id' => '0193a1b2-0000-7000-8000-00000000b002', 'organization_id' => self::LED, 'source' => 'ident', 'kind' => 'assignment', 'entry_id' => 'i-1',
            'effect' => 'locked', 'security_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $after = RightsOverview::current();
        $this->assertSame([], $after['roles']);
        $this->assertSame([$before['available'], $before['assigned_by']], [$after['available'], $after['assigned_by']]);
    }

    /** F119 i: Ohne freigegebenes Recht steht die Rolle mit leerer Liste. */
    public function test_role_without_effective_right(): void
    {
        DB::table('access_states')->where('organization_id', self::LED)->update(['released' => json_encode([])]);
        $this->viaIdent([['role' => 'reader']]);
        $overview = RightsOverview::current();
        $this->assertSame([['Lesen', []]], array_map(fn (array $role): array => [$role['name'], $role['rights']], $overview['roles']));
        $this->assertSame([], $overview['available']);
    }

    public function test_without_gates(): void
    {
        $this->signedIn(self::PERSON);
        app()->offsetUnset('eduksx.access.gates.sources');
        $this->expectException(LogicException::class);
        RightsOverview::current();
    }

    /** RU3, MX5: lokale Sitzung eines verknüpften Kontos zeigt nur die Grundrechte. */
    public function test_local_session_of_a_linked_account(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->signedIn(self::PERSON);
        $this->assertSame(['session' => 'local_linked', 'organization' => null, 'basic_rights' => ['Eigene Beiträge schreiben'], 'access_role' => null, 'roles' => [], 'inactive' => [], 'suspended' => [], 'available' => [], 'assigned_by' => null],
            RightsOverview::current());
    }

    /** RU5, MX10: Ein Notfallkonto sieht nur seine feste Rolle, ohne Ende. */
    public function test_emergency_account(): void
    {
        EmergencyRole::set(self::EMERGENCY, 'AUFTRAG-1');
        $this->signedIn(self::EMERGENCY);
        $overview = RightsOverview::current();
        $this->assertSame([[__('eduksx::access.overview_unnamed_role'), null]], array_map(fn (array $role): array => [$role['name'], $role['valid_until']], $overview['roles']));
        $this->assertSame([], $overview['available']);
        $this->assertSame(['Modulrolle «signin_repair»: Bezeichnung für die Rechteübersicht fehlt.'], array_values(array_filter(RightsOverview::problems(), fn (string $p): bool => str_contains($p, 'signin'))));
    }

    /** RU6: nur Adresse oder https-Link. */
    public function test_contact_is_checked(): void
    {
        $this->viaIdent([['role' => 'reader']]);
        foreach ([['type' => 'url', 'value' => 'https://schule.example/rechte']] as $ok) {
            self::$contact = $ok;
            $this->assertSame($ok, RightsOverview::current()['assigned_by']['contact'] ?? null);
        }
        foreach ([null, ['type' => 'url', 'value' => 'http://schule.example'], ['type' => 'url', 'value' => 'javascript:alert(1)'], ['type' => 'url', 'value' => 'https://a:b@schule.example'],
            ['type' => 'email', 'value' => 'Sekretariat, 1. Stock'], ['type' => 'phone', 'value' => '044 000 00 00']] as $bad) {
            self::$contact = $bad;
            $this->assertSame(['office' => 'ident', 'contact' => null], RightsOverview::current()['assigned_by']);
        }
    }

    /** RU7: keine Kennung als Eingabe; nicht ohne Person, nicht für Gäste und Servicekonten. */
    public function test_only_from_the_session_of_a_person(): void
    {
        $this->assertSame([], (new ReflectionMethod(RightsOverview::class, 'current'))->getParameters());
        $steps = [
            fn () => $this->signedIn(null),
            fn () => $this->signedIn(self::PERSON)->attributes->set(ServiceCaller::ATTRIBUTE, new ServiceCaller('ident', 'dienst-1', [])),
            fn () => $this->viaIdent([['role' => 'reader']], 'guest'),
            function (): void {
                $this->signedIn(self::PERSON);
                app()->instance('request', Request::create('/'));   // ohne Sitzung
            },
        ];
        foreach ($steps as $step) {
            $step();
            try {
                RightsOverview::current();
                $this->fail('Erwartet: abgewiesen.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** RU7, GK9: begrenzt; die Überschreitung steht einmal im Sicherheitsprotokoll. */
    public function test_limit(): void
    {
        $this->signedIn(self::PERSON);
        for ($i = 0; $i < RightsOverview::PER_MINUTE; $i++) {
            RightsOverview::current();
        }
        foreach ([1, 2] as $ignored) {
            try {
                RightsOverview::current();
                $this->fail('Erwartet: begrenzt.');
            } catch (ThrottleRequestsException $e) {
                $this->assertArrayHasKey('Retry-After', $e->getHeaders());
            }
        }
        $this->assertSame(1, self::logged('access.overview.limited'));
    }

    public function test_without_texts(): void
    {
        RightsOverview::using(null);
        $this->signedIn(self::PERSON);
        $this->expectException(LogicException::class);
        RightsOverview::current();
    }

    /** RU5: Was der Schlüssel im Manifest nicht nennen darf. */
    public function test_manifest_rules(): void
    {
        $problems = fn (array $change): string => implode(' | ', AccessManifest::problems([...config('eduksx.access'), ...$change]));
        $right = config('eduksx.access.abilities')['terms.read'];
        $with = fn (array $ability, string $name = 'terms.extra'): string => $problems(['abilities' => [...config('eduksx.access.abilities'), $name => [...$right, ...$ability]],
            'roles' => [...config('eduksx.access.roles'), 'extra' => [$name]], 'overview_roles' => ['extra']]);

        $this->assertSame('', $with([]));
        $this->assertStringContainsString('unbekannte Modulrolle', $problems(['overview_roles' => ['nichts']]));
        $this->assertStringContainsString('Zugangsrolle', $problems(['overview_roles' => ['member']]));
        $this->assertStringContainsString('Plattformrollen', $problems(['overview_roles' => ['moderation']]));
        $this->assertStringContainsString('Notfallkonten', $problems(['overview_roles' => ['signin_repair']]));
        $this->assertStringContainsString('nur einmal', $problems(['overview_roles' => ['reader', 'reader']]));
        $this->assertStringContainsString('Liste', $problems(['overview_roles' => 'reader']));
        $this->assertStringContainsString('Governance', $problems(['function_roles' => ['pedagogy.teacher' => ['reader'], 'governance.security_officer' => ['reader']]]));
        $this->assertStringNotContainsString('Governance', $problems(['function_roles' => ['governance.security_officer' => ['lead']], 'overview_roles' => ['reader']]));   // nur ihre eigenen Rollen
        $this->assertStringContainsString('gehört zu', $with(['category' => 'technical']));
        $this->assertStringContainsString('gehört zu', $with(['category' => 'access']));
        $this->assertStringContainsString('gehört zu', $with([], 'audit.read'));
        $this->assertStringContainsString('nicht für Personen', $with(['actors' => ['service'], 'expiry_required' => true]));
    }

    /** RU5: Der Schlüssel zählt weder zum freigegebenen Stand noch zur Version des Manifests. */
    public function test_key_changes_no_right(): void
    {
        $with = config('eduksx.access');
        $without = $with;
        unset($without['overview_roles']);
        $this->assertSame(AccessManifest::fingerprint($without), AccessManifest::fingerprint($with));
        $this->assertSame(ManifestRelease::snapshot($without), ManifestRelease::snapshot($with));
    }

    /** Ohne eingeschalteten Sperrstand gelten keine Rollen: nur die Grundrechte. */
    public function test_without_access_state(): void
    {
        config(['eduksx.access_state.enabled' => false]);
        $this->signedIn(self::PERSON);
        $this->assertSame([], RightsOverview::current()['roles']);
        $this->assertSame(AccessState::enabled(), false);
    }

    /** VM12: im Modul vergebene Rolle mit eigener Herkunft; kommt sie auch aus einer Funktion, geht die Funktion vor. */
    public function test_role_assigned_in_the_module(): void
    {
        $module = ['role' => 'editor', 'origin' => 'module', 'assignment' => 'm-1', 'valid_until' => '2027-06-30T22:00:00Z'];
        $this->viaIdent([['role' => 'reader'], $module]);
        $overview = RightsOverview::current();
        $this->assertSame(['ident', 'module'], array_column($overview['roles'], 'origin'));
        $this->assertSame('2027-06-30', $overview['roles'][1]['valid_until']);
        $this->assertSame(['Begriffe lesen', 'Begriffe schreiben', 'Begriffe veröffentlichen'], $overview['roles'][1]['rights']);

        foreach ([[['role' => 'editor'], $module], [$module, ['role' => 'editor']]] as $entries) {
            $this->viaIdent($entries);
            $this->assertSame(['ident'], array_column(RightsOverview::current()['roles'], 'origin'));
        }
        // zählt nicht als Funktion an der Schule: allein damit keine Liste ausgegrauter Rollen (VM4)
        $this->viaIdent([$module]);
        $this->assertSame([], RightsOverview::current()['available']);
    }

    /** RU5: Ausgegraut erscheint auch eine Rolle, die nur im Modul vergeben wird, sobald die Schule sie freigegeben hat. */
    public function test_role_assignable_only_in_the_module(): void
    {
        config(['eduksx.access.overview_roles' => ['lead'], 'eduksx.access.assignable_roles' => ['lead'], 'eduksx.access.function_roles' => ['pedagogy.teacher' => ['member', 'reader']]]);
        $released = ReleasedState::of();
        DB::table('access_states')->where('organization_id', self::LED)->update(['released' => json_encode($released['roles'])]);
        $this->viaIdent([['role' => 'reader']]);
        $this->assertSame([], RightsOverview::current()['available']);
        DB::table('access_states')->where('organization_id', self::LED)->update(['released' => json_encode((array) $released['roles'] + ['@assignable' => ['lead']])]);
        $this->viaIdent([['role' => 'reader']]);
        $this->assertSame(['Fachleitung'], array_column(RightsOverview::current()['available'], 'name'));
    }

    /** VM12, VM21: ausgesetzte Rollen nur mit Beginn und Ende, ohne Recht und nicht als ausgegraute; vergangene fehlen. */
    public function test_suspended_roles(): void
    {
        $this->viaIdent([['role' => 'reader']], suspended: [['role' => 'editor', 'since' => '2026-12-23', 'until' => '2027-01-22'], ['role' => 'lead', 'since' => '2026-11-01', 'until' => '2026-12-22']]);
        $overview = RightsOverview::current();
        $this->assertSame([['name' => 'Redaktion', 'description' => null, 'since' => '2026-12-23', 'until' => '2027-01-22']], $overview['suspended']);
        $this->assertSame(['Lesen'], array_column($overview['roles'], 'name'));
        $this->assertNotContains('Redaktion', array_column($overview['available'], 'name'));
        $this->assertSame('ident', $overview['assigned_by']['office'] ?? null);

        $this->signedIn(self::PERSON);   // lokale Sitzung: nichts davon
        $this->assertSame([], RightsOverview::current()['suspended'] ?? []);
    }
}
