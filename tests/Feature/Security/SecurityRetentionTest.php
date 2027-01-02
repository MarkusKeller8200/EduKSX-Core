<?php

namespace EduKSX\Core\Tests\Feature\Security;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityHoldOverdue;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Aufbewahrung im Sicherheitsprotokoll (Core #188, K4, K5, K8; DB-Standard A7a, Rollenkonzept E40). */
final class SecurityRetentionTest extends TestCase
{
    use AssertsConformance;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    private const OTHER_ORG = '0193a1b2-0000-7000-8000-00000000c002';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000b001';

    private const ADMIN = '0193a1b2-0000-7000-8000-00000000b002';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    /** K4: Ein abgelaufener Eintrag mitten in der Kette wird zur leeren Hülle; die Kette bleibt prüfbar. */
    public function test_abgelaufener_eintrag_wird_zur_leeren_huelle(): void
    {
        $this->travel(-400)->days();
        SecurityLog::record('roles.changed', self::ORG, ['role' => 'editor'], 'Antrag 12', new Actor('user', self::ADMIN));
        SecurityLog::record('debug.enabled', self::ORG, ['minutes' => 30], 'Fehlersuche', new Actor('user', self::ADMIN));
        $this->travelBack();
        SecurityLog::record('debug.disabled', self::ORG);
        $before = DB::table('security_events')->orderBy('id')->get();

        $this->assertSame(1, SecurityLog::prune());

        $rows = DB::table('security_events')->orderBy('id')->get();
        $this->assertCount(4, $rows, 'drei Einträge und der Löschnachweis');
        $hull = (array) $rows[1];
        $this->assertNotNull($hull['erased_at']);
        $this->assertSame($before[1]->hash, $hull['hash']);
        $this->assertSame($before[1]->previous_hash, $hull['previous_hash']);
        foreach ([...SecurityRetention::CONTENT, ...SecurityRetention::CONTENT_V2] as $column) {
            $this->assertNull($hull[$column], "Hülle: {$column} ist leer");
        }
        $this->assertSame('roles.changed', $rows[0]->action, 'Rechteverwaltung: Frist 5 Jahre');

        $proof = $rows[3];
        $this->assertSame('security_log.pruned', $proof->action);
        $this->assertSame(['erased' => ['security' => 1], 'removed' => 0], json_decode((string) $proof->details, true));
        $this->assertNull($proof->actor_id);

        $result = SecurityLog::verify();
        $this->assertTrue($result['valid']);
        $this->assertSame([4, 1], [$result['entries'], $result['erased']]);
        $this->assertSame(0, SecurityLog::prune(), 'zweiter Lauf ohne Wirkung');
        $this->assertSame(4, DB::table('security_events')->count(), 'ohne Wirkung kein Nachweis');
    }

    /** PP11 (#683): Auch ohne Organisation hat jede Kategorie ihre Frist; einen Tag davor bleibt der Eintrag, einen Tag danach ist er leer. */
    public function test_jede_kategorie_ohne_organisation_hat_ihre_frist(): void
    {
        $actions = ['security' => 'auth.login_failed', ...array_flip(array_reverse(array_filter(SecurityRetention::PREFIXES, fn (string $category): bool => $category !== 'security')))];
        $this->assertEqualsCanonicalizing(array_keys(SecurityRetention::DAYS), array_keys($actions), 'jede Kategorie ist geprüft');
        foreach (SecurityRetention::DAYS as $category => $days) {
            foreach (['alt' => $days + 1, 'neu' => $days - 1] as $age => $back) {
                $this->travel(-$back)->days();
                SecurityLog::step($actions[$category].(preg_match('/[._]$/', $actions[$category]) === 1 ? 'geprueft' : ''), null, 'ok', null, ['age' => $age, 'category' => $category], null, Actor::system());
                $this->travelBack();
            }
        }

        $this->assertSame(count($actions), SecurityLog::prune());

        $left = DB::table('security_events')->whereNull('erased_at')->where('action', '<>', 'security_log.pruned')->pluck('details')->map(fn (mixed $d): array => (array) json_decode((string) $d, true));
        $this->assertSame(['neu'], $left->pluck('age')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(array_keys($actions), $left->pluck('category')->all());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** K4: Hüllen am Anfang der Kette werden entfernt; die Kette beginnt beim ältesten Eintrag mit Inhalt. */
    public function test_huellen_am_anfang_werden_entfernt(): void
    {
        $this->travel(-400)->days();
        SecurityLog::record('debug.enabled', self::ORG);
        SecurityLog::record('debug.disabled', self::ORG);
        $this->travelBack();
        SecurityLog::record('debug.enabled', self::ORG);

        $this->assertSame(2, SecurityLog::prune());

        $this->assertSame(['debug.enabled', 'security_log.pruned'], DB::table('security_events')->orderBy('id')->pluck('action')->all());
        $this->assertSame(['erased' => ['security' => 2], 'removed' => 2],
            json_decode((string) DB::table('security_events')->where('action', 'security_log.pruned')->value('details'), true));
        $result = SecurityLog::verify();
        $this->assertTrue($result['valid']);
        $this->assertSame(0, $result['erased']);
    }

    /** A7a Regel 3: Eine Hülle mit Inhalt oder mit geändertem Prüfwert bricht die Kette. */
    public function test_veraenderte_huelle_bricht_die_kette(): void
    {
        $this->travel(-400)->days();
        SecurityLog::record('roles.changed', self::ORG);
        SecurityLog::record('debug.enabled', self::ORG);
        $this->travelBack();
        SecurityLog::record('debug.disabled', self::ORG);
        SecurityLog::prune();
        $hull = DB::table('security_events')->whereNotNull('erased_at')->sole();

        DB::table('security_events')->where('id', $hull->id)->update(['reason' => 'nachgetragen']);
        $result = SecurityLog::verify();
        $this->assertFalse($result['valid']);
        $this->assertSame('#'.$hull->id, $result['broken_at']);

        DB::table('security_events')->where('id', $hull->id)->update(['reason' => null, 'hash' => str_repeat('a', 64)]);
        $this->assertFalse(SecurityLog::verify()['valid'], 'der Nachfolger verweist auf einen anderen Prüfwert');
    }

    /** Entscheid 2 (18.12.2026), E40: In der Rechteverwaltung läuft die Frist ab dem Ende-Eintrag desselben Ziels. */
    public function test_frist_laeuft_ab_dem_ende_eintrag_desselben_ziels(): void
    {
        $ended = ['type' => 'assignment', 'id' => '0193a1b2-0000-7000-8000-0000000a0001'];
        $running = ['type' => 'assignment', 'id' => '0193a1b2-0000-7000-8000-0000000a0002'];
        $this->travel(-2200)->days();
        SecurityLog::step('access.assignment.granted', $ended, 'ok', self::ORG);
        SecurityLog::step('access.assignment.granted', $running, 'ok', self::ORG);
        $this->travelBack();
        $this->travel(-1830)->days();
        SecurityLog::step('access.assignment.revoked', $ended, 'ok', self::ORG);
        $this->travelBack();
        SecurityLog::record('debug.enabled', self::ORG);

        $this->assertSame(2, SecurityLog::prune(), 'Vergabe und Entzug der beendeten Zuweisung');

        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.granted')->count(), 'ohne Ende läuft die Frist noch nicht');
        $this->assertSame($running['id'], DB::table('security_events')->where('action', 'access.assignment.granted')->value('target_id'));
        $this->assertSame(['roles' => 2], json_decode((string) DB::table('security_events')->where('action', 'security_log.pruned')->value('details'), true)['erased']);
        $this->assertTrue(SecurityLog::verify()['valid']);

        // Obergrenze: Ohne Ende-Eintrag bleibt ein Eintrag höchstens zehn Jahre
        config(['eduksx.security_log.max_days' => 2000]);
        $this->assertSame(1, SecurityLog::prune());
        $this->assertSame(0, DB::table('security_events')->where('action', 'access.assignment.granted')->count());
    }

    /**
     * F77 b, DB-E25 (#287, EduKSX-Architektur #250): Auch bei Zuordnung, eigener Rolle und Halt läuft die Frist ab dem
     * Ende des Ziels, mit oder ohne eigenen Ende-Eintrag.
     */
    public function test_frist_laeuft_ab_dem_ende_weiterer_ziele(): void
    {
        $superseded = ['type' => 'access_mapping', 'id' => '0193a1b2-0000-7000-8000-0000000a0011'];
        $current = ['type' => 'access_mapping', 'id' => '0193a1b2-0000-7000-8000-0000000a0012'];
        $role = ['type' => 'custom_role', 'id' => '0193a1b2-0000-7000-8000-0000000a0013'];
        $hold = ['type' => 'security_hold', 'id' => '0193a1b2-0000-7000-8000-0000000a0014'];
        $running = ['type' => 'security_hold', 'id' => '0193a1b2-0000-7000-8000-0000000a0015'];
        $request = ['type' => SecurityHolds::REQUEST_TARGET, 'id' => '0193a1b2-0000-7000-8000-0000000a0016'];
        $this->travel(-2200)->days();
        SecurityLog::step('access.mapping.published', $superseded, 'ok', self::ORG);
        SecurityLog::step('access.mapping.published', $current, 'ok', self::ORG);
        SecurityLog::step('access.role.created', $role, 'ok', self::ORG);
        $this->travelBack();
        $this->travel(-1830)->days();
        SecurityRetention::end($superseded);   // abgelöst: kein eigener Eintrag
        SecurityLog::step('access.role.archived', $role, 'ok', self::ORG);
        $this->travelBack();
        $this->travel(-800)->days();
        SecurityLog::step('security_log.hold_placed', $hold, 'ok', self::ORG);
        SecurityLog::step('security_log.hold_placed', $running, 'ok', self::ORG);
        SecurityLog::step('access.audit.hold_requested', $request, 'ok', self::ORG);
        SecurityLog::step('access.audit.hold_requested', ['type' => SecurityHolds::REQUEST_TARGET, 'id' => '0193a1b2-0000-7000-8000-0000000a0017'], 'denied', self::ORG);   // ab Ereignis
        $this->travelBack();
        $this->travel(-400)->days();
        SecurityLog::step('security_log.hold_released', $hold, 'ok', self::ORG);
        SecurityRetention::end($request);
        SecurityRetention::end(['type' => '', 'id' => 'x']);   // ohne Art: nichts
        $this->travelBack();
        SecurityLog::record('debug.enabled', self::ORG);

        $this->assertSame(7, SecurityLog::prune());

        $this->assertSame(['holds' => 4, 'roles' => 3], json_decode((string) DB::table('security_events')->where('action', 'security_log.pruned')->value('details'), true)['erased']);
        $this->assertSame([$current['id'], $running['id']], DB::table('security_events')->whereIn('action', ['access.mapping.published', 'security_log.hold_placed'])
            ->orderBy('id')->pluck('target_id')->all(), 'was noch gilt, bleibt über die Frist hinaus');
        $this->assertSame(4, DB::table('security_target_ends')->count());
        $this->assertSame('holds', SecurityRetention::category('access.audit.hold_confirmed'));
        $this->assertSame('security', SecurityRetention::category('access.audit.holds_viewed'));
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** E81, E77 l: Zugriffe mit `sensitive`-Rechten bleiben 5 Jahre, übrige Zugriffsentscheide (auch `elevated`) 12 Monate. */
    public function test_zugriffe_mit_sensitive_bleiben_fuenf_jahre(): void
    {
        $this->travel(-400)->days();
        SecurityLog::step('access.decision.sensitive', null, 'ok', self::ORG, ['ability' => 'pupils.support'], null, new Actor('user', self::PERSON));
        SecurityLog::step('access.decision.allowed', null, 'ok', self::ORG, ['ability' => 'pupils.read_protected', 'elevated' => true], null, new Actor('user', self::PERSON));
        $this->travelBack();

        $this->assertSame(1, SecurityLog::prune(), 'nach 12 Monaten nur der Zugriff mit erhöhtem Schutz');
        $this->assertSame(['access.decision.sensitive'], DB::table('security_events')->whereNull('erased_at')->where('action', 'like', 'access.decision.%')->pluck('action')->all());

        $this->travel(5 * 365 + 2)->days();
        SecurityLog::prune();   // nach 5 Jahren auch der Zugriff mit sensitive-Recht
        $this->assertSame(0, DB::table('security_events')->whereNull('erased_at')->where('action', 'like', 'access.decision.%')->count());
        $this->travelBack();
    }

    /**
     * PP11 (#683): Einträge ohne Organisation (Plattform) haben je Kategorie dieselbe Frist wie die einer Schule: einen Tag
     * vorher unberührt, danach leere Hülle.
     */
    public function test_eintraege_ohne_organisation_haben_je_kategorie_eine_frist(): void
    {
        $steps = ['security' => 'auth.login_failed', 'roles' => 'access.platform.granted', 'approvals' => 'access.delegation.granted',
            'sensitive' => 'access.audit.exported', 'emergency' => 'access.emergency_started', 'holds' => 'security_log.hold_placed'];
        $this->assertSame(array_keys(SecurityRetention::DAYS), array_keys($steps), 'neue Kategorie: hier ergänzen');

        foreach ($steps as $category => $action) {
            $this->assertSame($category, SecurityRetention::category($action));
            DB::table('security_events')->delete();
            $target = ['type' => 'probe', 'id' => '0193a1b2-0000-7000-8000-0000000b00'.str_pad((string) array_search($category, array_keys($steps), true), 2, '0', STR_PAD_LEFT)];
            SecurityLog::step($action, $target, 'ok', null, ['count' => 1], 'Grund', new Actor('user', self::PERSON));
            SecurityRetention::end($target);
            SecurityLog::record('debug.enabled', self::ORG);
            $id = DB::table('security_events')->where('action', $action)->value('id');
            $left = fn (): int => DB::table('security_events')->where('id', $id)->whereNotNull('reason')->count();

            $this->travel(SecurityRetention::DAYS[$category] - 1)->days();
            SecurityLog::prune();
            $this->assertSame(1, $left(), "{$category}: nie früher");
            $this->travel(2)->days();
            SecurityLog::prune();
            $this->assertSame(0, $left(), "{$category}: nach der Frist geleert");
            $this->travelBack();
        }
    }

    /** E40: Die Organisation stellt die Fristen ein; eigene Aktionen des Moduls erhalten eine Kategorie. */
    public function test_fristen_und_kategorien_sind_einstellbar(): void
    {
        $this->assertSame('roles', SecurityRetention::category('access.assignment.revoked'));
        $this->assertSame('security', SecurityRetention::category('access.assignments.viewed'));
        $this->assertSame('sensitive', SecurityRetention::category('access.matrix.exported'));
        $this->assertSame('sensitive', SecurityRetention::category('access.decision.exported'), 'Export mit erhöhtem Schutz (E77 l)');
        $this->assertSame('sensitive', SecurityRetention::category('access.decision.sensitive'), 'Zugriff mit sensitive-Recht (E81)');
        $this->assertSame('security', SecurityRetention::category('access.decision.allowed'));
        $this->assertSame('emergency', SecurityRetention::category('access.emergency_started'));
        $this->assertSame('security', SecurityRetention::category('reports.read'));
        $this->assertSame([365, 1825], [SecurityRetention::days('security'), SecurityRetention::days('roles')]);

        config(['eduksx.security_log.categories' => ['reports.' => 'sensitive', 'reports.x' => 'unbekannt'],
            'eduksx.security_log.retention.sensitive' => 730, 'eduksx.security_log.retention.roles' => 0, 'eduksx.security_log.retention_days' => 180]);
        $this->assertSame('sensitive', SecurityRetention::category('reports.read'));
        $this->assertSame([180, 1825, 730], [SecurityRetention::days('security'), SecurityRetention::days('roles'), SecurityRetention::days('sensitive')]);
    }

    /** Entscheid 3 (18.12.2026), E40: Ein Halt nimmt eine benannte Auswahl von der Löschung aus und endet ausdrücklich. */
    public function test_halt_nimmt_eine_auswahl_von_der_loeschung_aus(): void
    {
        $this->travel(-400)->days();
        SecurityLog::record('login.failed', self::ORG, [], null, new Actor('user', self::PERSON));
        SecurityLog::record('login.failed', self::ORG, [], null, new Actor('user', self::ADMIN));
        SecurityLog::record('login.failed', self::OTHER_ORG, [], null, new Actor('user', self::PERSON));
        $this->travelBack();

        $hold = SecurityHolds::place(self::ORG, 'ISV-2026-014', SecurityHolds::INCIDENT, ['actor_id' => self::PERSON], now()->addMonths(3), self::ADMIN, new Actor('user', self::ADMIN));

        $this->assertSame(1, DB::table('security_hold_entries')->count(), 'nur die eigene Organisation');
        $placed = DB::table('security_events')->where('action', 'security_log.hold_placed')->sole();
        $this->assertSame([$hold, 'security_hold'], [$placed->target_id, $placed->target_type]);
        $this->assertStringNotContainsString('ISV-2026-014', (string) $placed->details.$placed->reason);
        $open = SecurityHolds::open(self::ORG);
        $this->assertSame([$hold, 'ISV-2026-014', 1, false], [$open[0]['id'], $open[0]['case_ref'], $open[0]['entries'], $open[0]['overdue']]);
        $this->assertSame([], SecurityHolds::open(self::OTHER_ORG));

        $this->assertSame(2, SecurityLog::prune());
        $this->assertSame(1, DB::table('security_events')->where('action', 'login.failed')->where('actor_id', self::PERSON)->count());

        $this->assertSame(1, SecurityHolds::release(self::ORG, $hold, new Actor('user', self::ADMIN)));
        $this->assertNull(DB::table('security_holds')->where('id', $hold)->value('responsible_id'));
        $this->assertSame(1, SecurityLog::prune());
        $this->assertSame(0, DB::table('security_events')->where('action', 'login.failed')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);

        $this->expectException(InvalidArgumentException::class);
        SecurityHolds::release(self::ORG, $hold);
    }

    /** A7a Regel 8: kein Halt für die ganze Organisation, nur mit Geschäftsnummer, Überprüfung höchstens ein Jahr voraus. */
    public function test_halt_verlangt_auswahl_geschaeftsnummer_und_ueberpruefung(): void
    {
        SecurityLog::record('login.failed', self::ORG, [], null, new Actor('user', self::PERSON));
        $attempts = [
            [self::ORG, 'ISV-1', SecurityHolds::INCIDENT, [], now()->addMonth()],
            [self::ORG, ' ', SecurityHolds::INCIDENT, ['actor_id' => self::PERSON], now()->addMonth()],
            [self::ORG, 'ISV-1', 'vorsorglich', ['actor_id' => self::PERSON], now()->addMonth()],
            [self::ORG, 'ISV-1', SecurityHolds::REQUEST, ['actor_id' => self::PERSON], now()->addYears(2)],
            [self::ORG, 'ISV-1', SecurityHolds::REQUEST, ['actor_id' => self::PERSON], now()->subDay()],
            [self::OTHER_ORG, 'ISV-1', SecurityHolds::REQUEST, ['actor_id' => self::PERSON], now()->addMonth()],
        ];
        foreach ($attempts as $n => [$organization, $case, $kind, $select, $review]) {
            try {
                SecurityHolds::place($organization, $case, $kind, $select, $review);
                $this->fail("Versuch {$n} angenommen.");
            } catch (InvalidArgumentException) {
                $this->assertSame(0, DB::table('security_holds')->count());
            }
        }

        $hold = SecurityHolds::place(self::ORG, 'ISV-1', SecurityHolds::REQUEST, ['actor_id' => self::PERSON], now()->addMonth());
        SecurityHolds::extend(self::ORG, $hold, now()->addMonths(6));
        $this->assertSame(now()->addMonths(6)->utc()->toDateString(), substr((string) DB::table('security_holds')->value('review_on'), 0, 10));
        $this->assertSame(0, SecurityHolds::overdue());
        $this->travel(7)->months();
        $this->assertSame(1, SecurityHolds::overdue());
        $this->assertTrue(SecurityHolds::open(self::ORG)[0]['overdue']);
        $this->artisan('eduksx:sicherheitsprotokoll')->expectsOutputToContain('1 Halt(e) mit fälliger Überprüfung')->assertSuccessful();
    }

    /** F78 b: Ein überfälliger Halt wirkt weiter und wird nach 30 Tagen einmal gemeldet; nach 5 Jahren endet jeder Halt. */
    public function test_halt_wird_gemeldet_und_endet_nach_der_hoechstdauer(): void
    {
        Event::fake([SecurityHoldOverdue::class]);
        SecurityLog::record('login.failed', self::ORG, [], null, new Actor('user', self::PERSON));
        $hold = SecurityHolds::place(self::ORG, 'ISV-2', SecurityHolds::INCIDENT, ['actor_id' => self::PERSON], now()->addMonth());

        $this->travel(45)->days();   // Überprüfung seit 15 Tagen fällig
        $this->assertSame(0, SecurityHolds::escalate());
        $this->travel(30)->days();   // seit 45 Tagen fällig
        $this->assertSame(1, SecurityHolds::escalate());
        $this->assertSame(0, SecurityHolds::escalate(), 'je fälligem Datum nur einmal');
        Event::assertDispatchedTimes(SecurityHoldOverdue::class, 1);
        Event::assertDispatched(SecurityHoldOverdue::class, fn (SecurityHoldOverdue $event): bool => $event->holdId === $hold && $event->organizationId === self::ORG);
        $this->assertSame(1, DB::table('security_hold_entries')->count(), 'der Halt wirkt weiter');
        $this->assertStringNotContainsString('ISV-2', (string) DB::table('security_events')->where('action', 'security_log.hold_escalated')->value('details'));
        $this->travel(366)->days();
        $this->assertSame(1, SecurityHolds::escalate(), 'der Merker zählt zwölf Monate, auch wenn der Eintrag bis zum Ende des Halts bleibt');

        $this->travelBack();
        $this->travel(4)->years();
        SecurityHolds::extend(self::ORG, $hold, now()->addMonths(11));
        $this->travel(6)->months();
        try {
            SecurityHolds::extend(self::ORG, $hold, now()->addMonths(11));
            $this->fail('Über die Höchstdauer hinaus lässt sich kein Halt verlängern.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, SecurityHolds::expire());
        }
        $this->travel(7)->months();
        $this->assertSame(1, SecurityHolds::expire());
        $this->assertSame(0, DB::table('security_hold_entries')->count());
        $released = DB::table('security_events')->where('action', 'security_log.hold_released')->sole();
        $this->assertSame('max_duration', json_decode((string) $released->details, true)['cause']);
        $this->assertSame('console', $released->actor_type);
    }

    /** Entscheid 4 (18.12.2026), K5: Beim Vergessen werden Einträge mit dem Konto in den Angaben zur Hülle. */
    public function test_vergessen_macht_eintraege_mit_dem_konto_in_den_angaben_zur_huelle(): void
    {
        SecurityLog::record('roles.changed', self::ORG, ['user_id' => self::PERSON, 'role' => 'editor'], null, new Actor('user', self::ADMIN));
        SecurityLog::record('roles.changed', self::ORG, ['role' => 'editor'], 'Auftrag für '.self::PERSON, new Actor('user', self::ADMIN));
        SecurityLog::record('login.succeeded', self::ORG, [], null, new Actor('user', self::PERSON));
        SecurityLog::record('roles.changed', self::ORG, ['user_id' => self::ADMIN], null, new Actor('user', self::ADMIN));

        $this->assertSame(3, SecurityLog::forget(self::PERSON));

        $rows = DB::table('security_events')->orderBy('id')->get();
        $this->assertNotNull($rows[0]->erased_at);
        $this->assertNotNull($rows[1]->erased_at);
        $this->assertNull($rows[2]->erased_at);
        $this->assertNull($rows[2]->actor_id);
        $this->assertSame('roles.changed', $rows[3]->action);
        $this->assertSame(0, DB::table('security_events')->whereRaw('lower(cast(details as text)) like ?', ['%'.self::PERSON.'%'])->count());
        $result = SecurityLog::verify();
        $this->assertTrue($result['valid']);
        $this->assertSame(2, $result['erased']);
    }

    /** K5 und Halt: Gehaltene Einträge eines gelöschten Kontos bleiben bis zum Ende des Halts und werden dann geleert. */
    public function test_vergessen_wartet_auf_das_ende_des_halts(): void
    {
        SecurityLog::record('login.failed', self::ORG, [], null, new Actor('user', self::PERSON));
        SecurityLog::record('roles.changed', self::ORG, ['user_id' => self::PERSON], null, new Actor('user', self::ADMIN));
        $event = (string) DB::table('security_events')->where('action', 'login.failed')->value('event_id');
        $hold = SecurityHolds::place(self::ORG, 'DSB-7', SecurityHolds::PROCEEDING, ['event_ids' => [$event]], now()->addMonth(), self::PERSON);

        $this->assertSame(1, SecurityLog::forget(self::PERSON), 'nur der Eintrag ohne Halt');

        $this->assertSame(self::PERSON, DB::table('security_events')->where('action', 'login.failed')->value('actor_id'));
        $this->assertSame('actor', DB::table('security_hold_entries')->value('forget_mode'));
        $forgotten = DB::table('security_events')->where('action', 'security_log.forgotten')->sole();
        $this->assertSame(['erased' => 1, 'cleared' => 0, 'deferred' => 1], json_decode((string) $forgotten->details, true));
        $this->assertStringNotContainsString(self::PERSON, (string) $forgotten->details.$forgotten->actor_id.$forgotten->target_id);
        $this->assertNull(DB::table('security_holds')->value('responsible_id'), 'auch die verantwortliche Person wird vergessen');

        SecurityHolds::release(self::ORG, $hold);

        $kept = DB::table('security_events')->where('action', 'login.failed')->sole();
        $this->assertNull($kept->actor_id, 'nachgeholt wird nur, was ohne Halt geschehen wäre: der Bezug fällt weg, der Eintrag bleibt');
        $this->assertNull($kept->erased_at);
        $this->assertSame(1, DB::table('security_events')->whereNotNull('erased_at')->count());
        $this->assertSame(['entries' => 1, 'erased' => 0], json_decode((string) DB::table('security_events')->where('action', 'security_log.hold_released')->value('details'), true));
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** K5 und Halt: Steht das Konto in den Angaben eines gehaltenen Eintrags, wird er beim Aufheben zur Hülle. */
    public function test_gehaltener_eintrag_mit_konto_in_den_angaben_wird_beim_aufheben_geleert(): void
    {
        SecurityLog::record('roles.changed', self::ORG, ['user_id' => self::PERSON, 'count' => 4711, 'nested' => ['by' => 'Admin-7']], null, new Actor('user', self::ADMIN));
        $event = (string) DB::table('security_events')->value('event_id');
        $hold = SecurityHolds::place(self::ORG, 'DSB-8', SecurityHolds::REQUEST, ['event_ids' => [$event]], now()->addMonth());

        $this->assertSame(0, SecurityLog::forget('user_id'), 'Schlüsselnamen sind keine Treffer');
        $this->assertSame(0, SecurityLog::forget('471'), 'nur ganze Werte');
        $this->assertSame(0, SecurityLog::forget(self::PERSON));
        $this->assertSame('erase', DB::table('security_hold_entries')->value('forget_mode'));
        SecurityHolds::release(self::ORG, $hold);
        $this->assertNotNull(DB::table('security_events')->orderBy('id')->value('erased_at'));
        $this->assertTrue(SecurityLog::verify()['valid']);

        SecurityLog::record('roles.changed', self::ORG, ['count' => 4711, 'nested' => ['by' => 'Admin-7']]);
        $this->assertSame(1, SecurityLog::forget('admin-7'), 'verschachtelte Werte, ohne Gross- und Kleinschreibung');
        SecurityLog::record('roles.changed', self::ORG, ['user_id' => 4711, 'count' => 12]);
        $this->assertSame(0, SecurityLog::forget('12'), 'Zählwerte sind keine Kennung');
        $this->assertSame(1, SecurityLog::forget('4711'), 'Zahl unter einem Schlüssel, der eine Kennung nennt');
    }

    /** #410: Ein zweiter Halt übernimmt die Vormerkung nach einer Kontolöschung; nachgeholt wird mit dem letzten Halt. */
    public function test_zweiter_halt_uebernimmt_die_vormerkung_der_kontoloeschung(): void
    {
        SecurityLog::record('login.failed', self::ORG, [], null, new Actor('user', self::PERSON));
        SecurityLog::record('roles.changed', self::ORG, ['user_id' => self::PERSON], null, new Actor('user', self::ADMIN));
        $select = ['event_ids' => array_map(strval(...), DB::table('security_events')->pluck('event_id')->all())];
        $first = SecurityHolds::place(self::ORG, 'DSB-9', SecurityHolds::PROCEEDING, $select, now()->addMonth());
        $this->assertSame(0, SecurityLog::forget(self::PERSON));

        $second = SecurityHolds::place(self::ORG, 'DSB-10', SecurityHolds::PROCEEDING, $select, now()->addMonth());
        $this->assertEqualsCanonicalizing(['actor', 'erase'], DB::table('security_hold_entries')->where('security_hold_id', $second)->pluck('forget_mode')->all());

        SecurityHolds::release(self::ORG, $first);
        $this->assertSame(self::PERSON, DB::table('security_events')->where('action', 'login.failed')->value('actor_id'), 'der zweite Halt wirkt');
        SecurityHolds::release(self::ORG, $second);
        $this->assertNull(DB::table('security_events')->where('action', 'login.failed')->value('actor_id'));
        $this->assertSame(0, DB::table('security_events')->whereRaw('lower(cast(details as text)) like ?', ['%'.self::PERSON.'%'])->count());
        $this->assertSame(1, DB::table('security_events')->whereNotNull('erased_at')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** #410: Halte von vor der Korrektur tragen die Vormerkung nicht; sie geht beim Aufheben auf den verbleibenden Halt über. */
    public function test_vormerkung_geht_beim_aufheben_auf_den_verbleibenden_halt_ueber(): void
    {
        SecurityLog::record('roles.changed', self::ORG, ['user_id' => self::PERSON], null, new Actor('user', self::ADMIN));
        $select = ['event_ids' => [(string) DB::table('security_events')->value('event_id')]];
        $first = SecurityHolds::place(self::ORG, 'DSB-11', SecurityHolds::PROCEEDING, $select, now()->addMonth());
        $second = SecurityHolds::place(self::ORG, 'DSB-12', SecurityHolds::PROCEEDING, $select, now()->addMonth());
        SecurityLog::forget(self::PERSON);
        DB::table('security_hold_entries')->where('security_hold_id', $second)->update(['forget_mode' => null]);

        SecurityHolds::release(self::ORG, $first);
        $this->assertSame('erase', DB::table('security_hold_entries')->where('security_hold_id', $second)->value('forget_mode'));
        SecurityHolds::release(self::ORG, $second);
        $this->assertSame(1, DB::table('security_events')->whereNotNull('erased_at')->count());
    }

    public function test_vormerkungen_zusammenfuehren(): void
    {
        foreach ([[null, null, null], [null, 'actor', 'actor'], ['target', null, 'target'], ['actor', 'actor', 'actor'], ['actor', 'target', 'both'],
            ['both', 'actor', 'both'], ['erase', 'both', 'erase'], ['actor', 'erase', 'erase']] as [$a, $b, $expected]) {
            $this->assertSame($expected, SecurityHolds::mergeForget($a, $b));
        }
    }

    /** Auflage der Datenschutzprüfung: Das Ende eines Ziels gilt auch, wenn der Ende-Eintrag vor den übrigen geleert wird. */
    public function test_ende_gilt_auch_nach_dem_leeren_des_ende_eintrags(): void
    {
        $target = ['type' => 'assignment', 'id' => '0193a1b2-0000-7000-8000-0000000a0003'];
        $this->travel(-2200)->days();
        $granted = SecurityLog::step('access.assignment.granted', $target, 'ok', self::ORG);
        $this->travelBack();
        $this->travel(-1830)->days();
        SecurityLog::step('access.assignment.revoked', $target, 'ok', self::ORG);
        $this->travelBack();
        $hold = SecurityHolds::place(self::ORG, 'ISV-3', SecurityHolds::INCIDENT, ['event_ids' => [$granted]], now()->addMonth());

        $this->assertSame(1, SecurityLog::prune(), 'der Ende-Eintrag läuft ab, die Vergabe ist gehalten');
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.granted')->count());
        SecurityHolds::release(self::ORG, $hold);
        $this->assertSame(1, SecurityLog::prune(), 'nach dem Halt gilt die Frist ab dem festgehaltenen Ende, nicht die Obergrenze');
        $this->assertSame(0, DB::table('security_events')->where('action', 'access.assignment.granted')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** Ohne die neue Migration löscht der Lauf wie bisher ganze Einträge nach der Grundfrist. */
    public function test_ohne_loeschmarke_bleibt_es_beim_bisherigen_loeschen(): void
    {
        Schema::drop('security_events');
        (require __DIR__.'/../../../database/migrations/security/2026_11_26_000200_create_security_events_table.php')->up();
        $this->assertFalse(SecurityRetention::installed());
        $this->travel(-400)->days();
        SecurityLog::record('debug.enabled', self::ORG);
        $this->travelBack();
        SecurityLog::record('debug.disabled', self::ORG);

        $this->assertSame(1, SecurityLog::prune());
        $this->assertSame(['debug.disabled'], DB::table('security_events')->pluck('action')->all());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    public function test_tabellen_entsprechen_dem_db_standard(): void
    {
        $this->assertDatabaseConforms();
        $this->assertDataClassesComplete();
    }
}
