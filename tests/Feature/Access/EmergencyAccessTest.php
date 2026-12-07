<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\AbilityMatrix;
use EduKSX\Core\Access\EmergencyAccess;
use EduKSX\Core\Access\EmergencyAccessChanged;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Protokollierter Notfallzugriff auf besonders schützenswerte Rechte (#66, Entscheid 06.12.2026). */
final class EmergencyAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-0000000000a1';

    private const OTHER_ORG = '0193a1b2-0000-7000-8000-0000000000b2';

    private EmergencyUser $super;

    private EmergencyUser $person;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', [
            'abilities' => [
                'terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen'],
                'people.read_sensitive' => ['scope_action' => 'read', 'label' => 'Förderdaten lesen', 'sensitive' => true],
            ],
            'roles' => ['reader' => ['terms.read'], 'editor' => ['reader'], 'admin' => ['editor']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = new EmergencyUser;
        $this->super->id = '0193a1b2-0000-7000-8000-00000000c0de';
        $this->person = new EmergencyUser;
        $this->person->id = '0193a1b2-0000-7000-8000-00000000beef';
        Abilities::registerGates(fn () => [], null, fn (EmergencyUser $u) => $u->id === $this->super->id);
        Context::add('organization_id', self::ORG);
    }

    private function request(bool $stepUp = true): Request
    {
        $request = Request::create('/admin/notfall', 'POST');
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(10)));
        if ($stepUp) {
            StepUp::confirmed($request);
        }

        return $request;
    }

    public function test_notfallzugriff_gibt_befristet_frei_und_wird_protokolliert(): void
    {
        Event::fake([EmergencyAccessChanged::class]);
        $this->assertFalse(Gate::forUser($this->super)->allows('people.read_sensitive'), 'ohne Notfallzugriff nicht');

        Carbon::setTestNow('2026-12-06 10:00:00');
        $until = EmergencyAccess::start($this->request(), $this->super, self::ORG, 'Auftrag SL-2026-17', 30);
        $this->assertSame('2026-12-06T10:30:00Z', $until->toIso8601ZuluString());

        $this->assertTrue(Gate::forUser($this->super)->allows('people.read_sensitive'));
        $this->assertTrue(Gate::forUser($this->super)->allows('people.read_sensitive'));
        $this->assertFalse(Gate::forUser($this->person)->allows('people.read_sensitive'), 'nur der Super-Admin');
        Context::add('organization_id', self::OTHER_ORG);
        $this->assertFalse(Gate::forUser($this->super)->allows('people.read_sensitive'), 'nur für diese Organisation');
        Context::add('organization_id', self::ORG);

        Carbon::setTestNow('2026-12-06 10:30:01');
        $this->assertFalse(Gate::forUser($this->super)->allows('people.read_sensitive'), 'abgelaufen gilt sofort als aus');
        $this->assertSame([$this->super->id.'|'.self::ORG], EmergencyAccess::expire());
        $this->assertSame([], EmergencyAccess::grants());
        Carbon::setTestNow();

        $this->assertSame(
            ['access.emergency_started', 'access.emergency_used', 'access.emergency_expired'],
            DB::table('security_events')->orderBy('id')->pluck('action')->all(),
            'Beginn, erste Nutzung des Rechts und Ablauf im Sicherheitsprotokoll',
        );
        $this->assertSame('Auftrag SL-2026-17', DB::table('security_events')->where('action', 'access.emergency_started')->value('reason'));
        Event::assertDispatched(EmergencyAccessChanged::class, fn (EmergencyAccessChanged $e) => $e->kind === 'started' && $e->organizationId === self::ORG);
        Event::assertDispatched(EmergencyAccessChanged::class, fn (EmergencyAccessChanged $e) => $e->kind === 'expired');
    }

    public function test_vorzeitig_beenden(): void
    {
        Event::fake([EmergencyAccessChanged::class]);
        EmergencyAccess::start($this->request(), $this->super, self::ORG, 'Auftrag SL-2026-18');

        $this->assertTrue(EmergencyAccess::end($this->super, self::ORG, 'erledigt'));
        $this->assertFalse(Gate::forUser($this->super)->allows('people.read_sensitive'));
        $this->assertFalse(EmergencyAccess::end($this->super, self::ORG));
        Event::assertDispatched(EmergencyAccessChanged::class, fn (EmergencyAccessChanged $e) => $e->kind === 'ended');
    }

    public function test_regeln_beim_ausloesen(): void
    {
        $cases = [
            'nur der Super-Admin' => fn () => EmergencyAccess::start($this->request(), $this->person, self::ORG, 'Auftrag 1'),
            'Step-up' => fn () => EmergencyAccess::start($this->request(stepUp: false), $this->super, self::ORG, 'Auftrag 1'),
            'höchstens 60 Minuten' => fn () => EmergencyAccess::start($this->request(), $this->super, self::ORG, 'Auftrag 1', 61),
            'Grund' => fn () => EmergencyAccess::start($this->request(), $this->super, self::ORG, '  '),
            'je Organisation' => fn () => EmergencyAccess::start($this->request(), $this->super, 'alle', 'Auftrag 1'),
        ];
        foreach ($cases as $needle => $case) {
            try {
                $case();
                $this->fail("{$needle}: hätte scheitern müssen.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($needle, $e->errors()['emergency'][0]);
            }
        }
        $this->assertSame([], EmergencyAccess::grants());
        $this->assertSame(0, DB::table('security_events')->count());
    }

    public function test_matrix_erklaert_den_weg(): void
    {
        $this->assertStringContainsString('protokollierten Notfallzugriff: je Organisation höchstens 60 Minuten', AbilityMatrix::markdown());
    }
}

/** Konto mit UUID als Schlüssel. */
final class EmergencyUser extends User
{
    protected $keyType = 'string';

    public $incrementing = false;
}
