<?php

namespace EduKSX\Core\Tests\Feature\Settings;

use EduKSX\Core\Settings\SchoolAppearance;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Erscheinungsbild der Schule (#597, KONZEPT-DESIGN §5). */
final class SchoolAppearanceTest extends TestCase
{
    use RefreshDatabase;

    private const FACTORY = [
        'stil' => 'klassisch', 'moduleSymbols' => 'stil', 'theme' => 'eduksx', 'density' => 'normal', 'align' => 'auto',
        'alignInHeader' => false, 'reduceMotion' => false, 'reduceTransparency' => false, 'themes' => ['eduksx', 'blau', 'violett', 'neutral'],
    ];

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
    }

    private function settings(bool $enabled = true): Settings
    {
        config(['eduksx.appearance.enabled' => $enabled]);
        $this->app?->forgetScopedInstances();

        return app(Settings::class);
    }

    public function test_off_by_default(): void
    {
        $this->assertFalse(SchoolAppearance::enabled());
        $this->assertArrayNotHasKey('appearance.theme', app(Settings::class)->definitions());
        $this->assertSame(self::FACTORY, SchoolAppearance::current());
        $this->assertSame('', (string) SchoolAppearance::htmlAttributes());
    }

    public function test_keys_are_the_registered_settings(): void
    {
        $registered = array_filter(array_keys($this->settings()->definitions()), fn (string $key): bool => str_starts_with($key, 'appearance.'));

        $this->assertSame(SchoolAppearance::keys(), array_values($registered));
        $this->assertSame(self::FACTORY, SchoolAppearance::current());
    }

    public function test_school_sets_the_start_values(): void
    {
        $this->settings()->set([
            'appearance.style' => 'campus', 'appearance.module_symbols' => 'klar', 'appearance.theme' => 'blau', 'appearance.density' => 'kompakt',
            'appearance.align' => 'start', 'appearance.align_in_header' => true, 'appearance.reduce_motion' => true, 'appearance.reduce_transparency' => true,
        ]);

        $this->assertSame([
            'stil' => 'campus', 'moduleSymbols' => 'klar', 'theme' => 'blau', 'density' => 'kompakt', 'align' => 'start',
            'alignInHeader' => true, 'reduceMotion' => true, 'reduceTransparency' => true, 'themes' => ['eduksx', 'blau', 'violett', 'neutral'],
        ], SchoolAppearance::current());
        $this->assertSame(
            'data-theme="blau" data-stil="campus" data-symbole="klar" data-dichte="kompakt" data-bewegung="aus" data-transparenz="aus"',
            (string) SchoolAppearance::htmlAttributes(),
        );
    }

    public function test_locked_theme_is_not_offered_but_the_start_theme_always_is(): void
    {
        $settings = $this->settings();
        $settings->set(['appearance.theme_blau' => false, 'appearance.theme_violett' => false]);
        $this->assertSame(['eduksx', 'neutral'], SchoolAppearance::current()['themes']);

        $settings->set(['appearance.theme' => 'violett']);
        $this->assertSame(['eduksx', 'violett', 'neutral'], SchoolAppearance::current()['themes']);
        $this->assertArrayNotHasKey('appearance.theme_eduksx', $settings->definitions());
    }

    public function test_module_defaults_ignore_invalid_values(): void
    {
        config(['eduksx.appearance.defaults' => ['stil' => 'glas', 'theme' => 'pink', 'alignInHeader' => true, 'reduceMotion' => 'ja', 'fremd' => 'x']]);
        $this->settings();

        $this->assertSame([...self::FACTORY, 'stil' => 'glas', 'alignInHeader' => true], SchoolAppearance::current());
    }

    public function test_unknown_choice_is_refused_and_a_stored_one_ignored(): void
    {
        $settings = $this->settings();
        DB::table('settings')->insert(['key' => 'appearance.style', 'value' => json_encode('alt"><script>'), 'updated_at' => now()]);

        $this->assertSame('klassisch', SchoolAppearance::current()['stil']);
        $this->assertSame('', (string) SchoolAppearance::htmlAttributes());
        $this->expectException(InvalidArgumentException::class);
        $settings->set(['appearance.theme' => 'pink']);
    }

    public function test_unreadable_settings_fall_back(): void
    {
        $this->settings();
        DB::beginTransaction();   // PostgreSQL bricht die Transaktion des Tests sonst ab
        Schema::drop('settings');
        $this->assertSame(self::FACTORY, SchoolAppearance::current());
        DB::rollBack();

        $this->app?->bind(Settings::class, fn () => throw new \RuntimeException('nicht lesbar'));
        $this->assertSame(self::FACTORY, SchoolAppearance::current());
    }
}
