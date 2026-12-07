<?php

namespace EduKSX\Core\Tests\Feature\Auth;

use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Auth\Totp;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** Step-up: frische TOTP-Bestätigung vor heiklen Aktionen (#50), Verhalten wie Registry. */
final class StepUpTest extends TestCase
{
    use RefreshDatabase;

    private string $secret;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.step_up.routes', true);
        $app['config']->set('eduksx.step_up.home', '/admin');
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        Schema::create('step_up_users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->unsignedBigInteger('two_factor_last_step')->nullable();
        });
        Route::middleware(['web', 'auth', 'eduksx.step-up'])->post('/admin/konten', fn () => 'geändert');
        Route::middleware(['web', 'auth', 'eduksx.step-up'])->get('/admin/konten', fn () => 'liste');
        $this->secret = Totp::secret();
    }

    protected function tearDown(): void
    {
        StepUp::verifyUsing(null);
        parent::tearDown();
    }

    private function user(bool $twoFactor = true): StepUpUser
    {
        $user = new StepUpUser;
        $user->forceFill([
            'id' => '0193a1b2-0000-7000-8000-00000000c001',
            'two_factor_secret' => $twoFactor ? $this->secret : null,
            'two_factor_confirmed_at' => $twoFactor ? now() : null,
        ])->save();

        return $user;
    }

    public function test_ohne_frische_bestaetigung_zur_seite_und_api_423(): void
    {
        $this->actingAs($this->user());

        $this->get('/admin/konten')->assertRedirect(route('eduksx.step-up'));
        $this->assertSame(url('/admin/konten'), session('url.intended'));
        $this->get(route('eduksx.step-up'))->assertOk()->assertSee('Aktion bestätigen')->assertSee('10 Minuten');
        $this->postJson('/admin/konten')->assertStatus(423)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'step_up_required');
    }

    public function test_richtiger_code_gilt_zehn_minuten_und_nur_einmal(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $code = Totp::code($this->secret);

        $this->get('/admin/konten');
        $this->post(route('eduksx.step-up.verify'), ['code' => $code])->assertRedirect(url('/admin/konten'));
        $this->post('/admin/konten')->assertOk()->assertSee('geändert');
        $this->assertNotNull($user->fresh()?->two_factor_last_step);

        $this->travel(9)->minutes();
        $this->post('/admin/konten')->assertOk();
        $this->travel(2)->minutes();
        $this->post('/admin/konten')->assertRedirect(route('eduksx.step-up'));

        // derselbe Code gilt nicht zweimal
        $this->travelBack();
        $this->post(route('eduksx.step-up.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertSame(1, DB::table('security_events')->where('action', 'mfa.step_up')->count());
    }

    public function test_falscher_code_und_sperre_nach_fuenf_versuchen(): void
    {
        $this->actingAs($this->user());
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('eduksx.step-up.verify'), ['code' => '000000'])->assertSessionHasErrors(['code' => 'Der Code stimmt nicht.']);
        }
        $this->post(route('eduksx.step-up.verify'), ['code' => Totp::code($this->secret)])->assertSessionHasErrors('code');
        $this->assertFalse(StepUp::isFresh(request()));
        $this->assertSame(5, DB::table('security_events')->where('action', 'login.failed')->count());
        $this->assertSame(1, DB::table('security_events')->where('action', 'login.locked')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    public function test_ohne_zweiten_faktor_keine_bestaetigung_und_eigene_pruefung(): void
    {
        $user = $this->user(false);
        $this->assertFalse(StepUp::verify($user, Totp::code($this->secret)));

        StepUp::verifyUsing(fn (User $u, string $code): bool => $code === 'test-123456');
        $this->assertTrue(StepUp::verify($user, 'test-123456'));
    }

    public function test_unbestaetigter_zweiter_faktor_gilt_nicht(): void
    {
        $user = $this->user();
        $user->forceFill(['two_factor_confirmed_at' => null])->save();

        $this->assertFalse(StepUp::verify($user->fresh(), Totp::code($this->secret)));
    }

    public function test_hoechstens_zehn_minuten(): void
    {
        config(['eduksx.auth.step_up_minutes' => 60]);
        $this->assertSame(10, StepUp::minutes());
        config(['eduksx.auth.step_up_minutes' => 5]);
        $this->assertSame(5, StepUp::minutes());
    }
}

final class StepUpUser extends User
{
    protected $table = 'step_up_users';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
