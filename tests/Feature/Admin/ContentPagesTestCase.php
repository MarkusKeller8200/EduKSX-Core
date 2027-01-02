<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\RoleRequestAccounts;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\Navigation;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Tests\Fixtures\Admin\PageAccounts;
use EduKSX\Core\Tests\Fixtures\Admin\PageUser;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/** Gemeinsamer Aufbau für die Seiten der Etappen 2 bis 4 (#679 bis #681). Nur erfundene Daten. */
abstract class ContentPagesTestCase extends TestCase
{
    use RefreshDatabase;

    protected const A = PageUser::ORG_A;

    protected const B = PageUser::ORG_B;

    /** @return list<string> */
    abstract protected function areas(): array;

    /** @return array<string, string|array<string, mixed>> Seite → Recht oder Angaben */
    abstract protected function pages(): array;

    /** @return array<string, list<string>> Rolle → Rechte */
    abstract protected function roles(): array;

    protected function defineDatabaseMigrations(): void
    {
        foreach ($this->areas() as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $roles = $this->roles();
        $abilities = [];
        foreach (array_unique(array_merge(...array_values($roles))) as $ability) {
            $abilities[$ability] = $ability === 'terms.read' ? ['scope_action' => 'read'] : ['scope_action' => 'admin', 'sensitive' => true];
        }
        $pages = [];
        foreach ($this->pages() as $page => $settings) {
            $pages[$page] = ['enabled' => true, 'view' => $page, ...(is_array($settings) ? $settings : ['ability' => $settings])];
        }
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'auth.providers.users' => ['driver' => 'eloquent', 'model' => PageUser::class],
            'eduksx.access' => ['abilities' => $abilities, 'roles' => $roles],
            'eduksx.step_up.routes' => true,
            'eduksx.account_management.contact' => 'kontrolle@schule.example',
            'eduksx.admin_pages' => ['middleware' => ['web', 'auth'], 'single_organization' => true, 'pages' => $pages],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        Schema::create('page_users', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('name');
            $t->string('role', 40);
            $t->uuid('organization_id')->nullable();
            $t->string('lock_reason')->nullable();
            $t->string('password')->default('');
        });
        $this->app->bind(ManagedAccounts::class, PageAccounts::class);
        $this->app->bind(RoleRequestAccounts::class, PageAccounts::class);
        Abilities::registerGates(fn (PageUser $user): array => explode(',', $user->role));
        AdminPages::renderUsing(fn (string $view, array $data) => response()->json(['view' => $view] + $data));
        Mail::fake();
    }

    protected function tearDown(): void
    {
        AdminPages::renderUsing(null);
        Navigation::forget();
        OrganizationContext::set(null);
        parent::tearDown();
    }

    protected function person(int $n, string $role, string $organization = self::A): PageUser
    {
        $user = new PageUser;
        $user->forceFill(['id' => sprintf('0193a1b2-0000-7000-8000-%012d', $n), 'name' => 'Person '.$n, 'role' => $role, 'organization_id' => $organization])->save();

        return $user;
    }

    /** Angemeldet in der eigenen Organisation, mit frischem zweitem Faktor. */
    protected function as(PageUser $user, bool $fresh = true): static
    {
        $this->actingAs($user);
        OrganizationContext::set($user->organization_id);
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => $user);
        $fresh ? StepUp::confirmed($request) : StepUp::forget($request);

        return $this;
    }

    /** @param  array<string, mixed>  $data */
    protected function step(string $page, string $step, array $data = []): TestResponse
    {
        return $this->postJson('/'.AdminPages::path($page).'/'.$step, $data);
    }

    protected function page(string $page): TestResponse
    {
        return $this->get('/'.AdminPages::path($page));
    }
}
