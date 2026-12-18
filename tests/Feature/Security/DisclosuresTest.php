<?php

namespace EduKSX\Core\Tests\Feature\Security;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\Disclosures;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/** Bekanntgaben an Stellen ohne Anmeldung (#317, F89): Grundlage und Kategorie der Stelle sind Pflicht. Nur erfundene Daten. */
final class DisclosuresTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000d001';

    private const PUPIL = '0193a1b2-0000-7000-8000-0000000c0317';

    private const ADMIN = '0193a1b2-0000-7000-8000-00000000b317';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
    }

    private static function disclose(string $basisType = Disclosures::LAW, string $basis = 'vsg-zh:§12', string $category = 'authority.school_office', array $records = [self::PUPIL], ?int $aggregate = null): string
    {
        return Disclosures::record(self::ORG, Disclosures::EXPORT, 'pupils.export', $basisType, $basis, $category, $records, $aggregate, new Actor('user', self::ADMIN));
    }

    /** F89: Der Eintrag zeigt Grundlage und Kategorie der Stelle, dazu Kanal, Recht, Modul und Referenzen; nichts zur empfangenden Person. */
    public function test_entry_shows_basis_and_recipient_category(): void
    {
        $this->assertNotSame('', self::disclose(basis: 'zgb:314c', records: ['01JFA7Z8QW3X5Y6Z7A8B9C0D1E']), 'ULID');
        DB::table('security_events')->delete();
        $event = self::disclose(Disclosures::ORDER, 'kesb:2027/14', 'authority.child_protection');

        $row = DB::table('security_events')->where('event_id', $event)->sole();
        $this->assertSame([Disclosures::MADE, 'ok', null], [$row->action, $row->result, $row->reason]);
        $this->assertSame(['channel' => 'export', 'ability' => 'pupils.export', 'module' => 'registry', 'basis_type' => 'order', 'basis' => 'kesb:2027/14',
            'recipient_category' => 'authority.child_protection', 'records' => [self::PUPIL], 'count' => 1], json_decode((string) $row->details, true));
        $this->assertSame('sensitive', SecurityRetention::category($row->action), '5 Jahre');
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** F89: Ohne Grundlage, mit Beschreibung statt Verweis, ohne oder mit unbekannter Kategorie wird abgewiesen und nichts geschrieben. */
    public function test_missing_basis_or_category_is_refused(): void
    {
        $cases = [
            'ohne Grundlage' => fn () => self::disclose(basis: ''),
            'Beschreibung' => fn () => self::disclose(basis: 'Meldung an Frau Muster'),
            'unbekannter Typ' => fn () => self::disclose(basisType: 'gefuehl'),
            'ohne Kategorie' => fn () => self::disclose(category: ''),
            'unbekannte Kategorie' => fn () => self::disclose(category: 'authority.kesb_bezirk_x'),
            'Prozessor' => fn () => self::disclose(category: 'processor'),
            'ohne Referenz' => fn () => self::disclose(records: []),
            'Name als Referenz' => fn () => self::disclose(records: ['anna.muster']),
            'zu viele' => fn () => self::disclose(records: array_map(fn (int $i): string => sprintf('0193a1b2-0000-7000-8000-%012d', $i), range(1, Disclosures::MAX_RECORDS + 1))),
            'zusammengefasst mit Referenz' => fn () => self::disclose(aggregate: 12),
            'zusammengefasst zu klein' => fn () => self::disclose(records: [], aggregate: Disclosures::MIN_AGGREGATE - 1),
            'Name ohne Leerzeichen' => fn () => self::disclose(basis: 'Hans.Muster'),
            'Name nach Quelle' => fn () => self::disclose(basis: 'kesb:Muster-Hans'),
            'AHV-Nummer' => fn () => self::disclose(basis: 'idg:756.1234.5678.97'),
            'Telefonnummer' => fn () => self::disclose(basis: 'law:0041791234567'),
            'ohne Quelle' => fn () => self::disclose(basis: '2027/14'),
            'Kanal' => fn () => Disclosures::record(self::ORG, 'mail', 'pupils.export', Disclosures::LAW, 'vsg-zh:§12', 'authority.police', [self::PUPIL]),
            'Recht' => fn () => Disclosures::record(self::ORG, Disclosures::EXPORT, 'Export', Disclosures::LAW, 'vsg-zh:§12', 'authority.police', [self::PUPIL]),
        ];
        foreach ($cases as $case => $call) {
            try {
                $call();
                $this->fail("angenommen: {$case}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('F89', $e->getMessage(), $case);
            }
        }
        $this->assertSame(0, DB::table('security_events')->count());
    }

    /** F89: Auch wer direkt ins Protokoll schreibt, kommt ohne Pflichtangaben oder mit Freitext nicht durch. */
    public function test_direct_writes_follow_the_contract(): void
    {
        foreach ([
            fn () => SecurityLog::record(Disclosures::MADE, self::ORG, ['channel' => 'export']),
            fn () => SecurityLog::record(Disclosures::MADE, self::ORG, ['channel' => 'export', 'ability' => 'pupils.export', 'basis_type' => 'law', 'basis' => 'vsg-zh:§12',
                'recipient_category' => 'authority.police', 'records' => [self::PUPIL], 'count' => 1], 'Anzeige gegen Vater'),
            fn () => SecurityLog::record('disclosure.noted', self::ORG, [], 'Freitext'),
            fn () => SecurityLog::record(Disclosures::MADE, self::ORG, ['channel' => 'export', 'ability' => 'pupils.export', 'basis_type' => 'law', 'basis' => 'vsg-zh:§12',
                'recipient_category' => 'authority.police', 'records' => [self::PUPIL], 'count' => 1, 'note' => 'Vater informiert']),
            fn () => SecurityLog::record(Disclosures::MADE, self::ORG, ['channel' => 'export', 'ability' => 'pupils.export', 'basis_type' => 'law', 'basis' => 'vsg-zh:§12',
                'recipient_category' => 'authority.police', 'records' => [self::PUPIL], 'count' => 7]),
        ] as $call) {
            try {
                $call();
                $this->fail('angenommen');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, DB::table('security_events')->count());
    }

    /** F89: Zusammengefasste Bekanntgabe ohne Referenzen, mit Anzahl; die Herausgabe kann danach als gescheitert vermerkt werden. */
    public function test_aggregate_and_failed(): void
    {
        $event = self::disclose(records: [], aggregate: 412);
        $details = json_decode((string) DB::table('security_events')->where('event_id', $event)->value('details'), true);
        $this->assertSame([412, true], [$details['count'], $details['aggregate']]);
        $this->assertArrayNotHasKey('records', $details);

        try {
            Disclosures::failed('0193a1b2-0000-7000-8000-00000000d002', $event);
            $this->fail('Folgeeintrag für fremde Organisation');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        Disclosures::failed(self::ORG, $event);
        $failed = DB::table('security_events')->where('action', Disclosures::FAILED)->sole();
        $this->assertSame(['failed', 'security_event', $event], [$failed->result, $failed->target_type, $failed->target_id]);
        $this->assertSame('sensitive', SecurityRetention::category(Disclosures::FAILED));
    }

    /** F89: Eigene Kategorien nur im Namensraum des Moduls; Kategorien des Core lassen sich nicht überschreiben. */
    public function test_module_categories_stay_in_their_namespace(): void
    {
        config(['eduksx.disclosures.recipient_categories' => [
            'module.registry.sports_office' => 'Sportamt', 'module.glossary.x' => 'fremd', 'sports_office' => 'ohne Namensraum', 'authority.police' => 'umbenannt',
        ]]);

        $this->assertSame('Sportamt', Disclosures::categories()['module.registry.sports_office']);
        $this->assertArrayNotHasKey('module.glossary.x', Disclosures::categories());
        $this->assertArrayNotHasKey('sports_office', Disclosures::categories());
        $this->assertSame('Polizei', Disclosures::categories()['authority.police']);
        self::disclose(category: 'module.registry.sports_office');
        $this->assertSame(1, DB::table('security_events')->count());
    }

    /** P1: Die Kopie im Anwendungsprotokoll trägt nur Zählwerte, nie Grundlage, Kategorie oder Referenzen. */
    public function test_application_log_gets_counts_only(): void
    {
        Log::spy();

        self::disclose(category: 'authority.police');

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []): bool {
            $copy = json_encode($context, JSON_THROW_ON_ERROR);

            return $message === 'eduksx.security.'.Disclosures::MADE && ($context['details'] ?? null) === ['count' => 1]
                && ! str_contains($copy, 'authority') && ! str_contains($copy, 'vsg-zh') && ! str_contains($copy, self::PUPIL);
        });
    }
}
