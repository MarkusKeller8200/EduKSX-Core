<?php

namespace EduKSX\Core\Tests\Feature\Auth;

use EduKSX\Core\Auth\AllowedDomains;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Settings\SettingSource;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/** Erlaubte E-Mail-Domains für neue Konten und Einladungen (#55), standardmässig aus. */
final class AllowedDomainsTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
    }

    protected function tearDown(): void
    {
        unset($_ENV[AllowedDomains::ENV], $_SERVER[AllowedDomains::ENV]);
        putenv(AllowedDomains::ENV);
        parent::tearDown();
    }

    private function settings(): Settings
    {
        return app(Settings::class);
    }

    public function test_ohne_liste_ist_jede_domain_erlaubt(): void
    {
        $this->assertSame([], AllowedDomains::list());
        $this->assertTrue(AllowedDomains::allows('person@irgendwo.example'));
        $this->assertSame(SettingSource::Default, $this->settings()->source(AllowedDomains::SETTING));
    }

    public function test_nur_erlaubte_domains_exakt_und_ohne_subdomains(): void
    {
        $this->settings()->set([AllowedDomains::SETTING => ' Schule.example , ksx.example ']);

        $this->assertSame(['schule.example', 'ksx.example'], AllowedDomains::list());
        $this->assertTrue(AllowedDomains::allows('a.b@schule.example'));
        $this->assertTrue(AllowedDomains::allows('A.B@KSX.EXAMPLE'));
        $this->assertFalse(AllowedDomains::allows('a@sub.schule.example'));
        $this->assertFalse(AllowedDomains::allows('a@schule.example.evil.example'));
        $this->assertFalse(AllowedDomains::allows('a@andere.example'));
        $this->assertFalse(AllowedDomains::allows('ohne-at'));
    }

    public function test_ungueltige_liste_wird_abgelehnt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->settings()->set([AllowedDomains::SETTING => 'schule.example; @ksx']);
    }

    public function test_umgebung_sperrt_die_einstellung(): void
    {
        $_ENV[AllowedDomains::ENV] = 'ksx.example';

        $this->assertSame(['ksx.example'], AllowedDomains::list());
        $this->assertSame(AllowedDomains::ENV, $this->settings()->locked(AllowedDomains::SETTING));
        $this->assertFalse(AllowedDomains::allows('a@schule.example'));
    }

    public function test_regel_fuer_formulare_mit_meldung(): void
    {
        app()->setLocale('de');
        $this->settings()->set([AllowedDomains::SETTING => 'schule.example']);

        $ok = Validator::make(['email' => 'a@schule.example'], ['email' => ['required', 'email', AllowedDomains::rule()]]);
        $this->assertTrue($ok->passes());

        $bad = Validator::make(['email' => 'a@andere.example'], ['email' => ['required', 'email', AllowedDomains::rule()]]);
        $this->assertFalse($bad->passes());
        $this->assertSame('Diese E-Mail-Domain ist nicht erlaubt. Erlaubt: schule.example.', $bad->errors()->first('email'));
    }
}
