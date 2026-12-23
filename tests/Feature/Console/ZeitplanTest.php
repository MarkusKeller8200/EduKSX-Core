<?php

namespace EduKSX\Core\Tests\Feature\Console;

use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Platform\LogPackage;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\StringInput;

/**
 * Zeitplan (#401): Jeder geplante Befehl nimmt seine Angaben so an, wie der Zeitplan sie als Kommandozeile übergibt.
 * Direkte Aufrufe (`$this->artisan(…, ['--prune' => true])`) zeigen das nicht: Laravel macht im Zeitplan aus `true`
 * den Wert `--prune='1'`, und ein Schalter ohne Wert bricht damit ab.
 */
final class ZeitplanTest extends TestCase
{
    use RefreshDatabase;

    /** Alle Befehle des Core mit allen Zusatzbereichen; ein neuer Eintrag gehört hierher. */
    private const COMMANDS = [
        'eduksx:anmeldemodus --erinnern',
        'eduksx:anmeldemodus --prune',
        'eduksx:archivangebote',
        'eduksx:bestandsabgleich --falls-faellig',
        'eduksx:debug --expire',
        'eduksx:kontoanfragen --prune',
        'eduksx:mailprotokoll --prune',
        'eduksx:passkey-durchsetzung --nachfuehren',
        'eduksx:protokollpaket --prune',
        'eduksx:rollenantraege --prune',
        'eduksx:sicherheitsprotokoll --prune',
        'eduksx:sicherungen --prune',
        'eduksx:zugriffsstand',
        'eduksx:zugriffsstand --voll',
        'eduksx:zuweisungen-pruefen',
    ];

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->root = sys_get_temp_dir().'/eduksx-zeitplan-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.logging.package.directory', $this->root.'/pakete');
        $app['config']->set('eduksx.backups.path', $this->root.'/sicherungen');
        $app['config']->set('eduksx.backups.work_path', $this->root.'/arbeit');
        $app['config']->set('eduksx.events.keys', ['test' => 'erfundener-schluessel-nur-fuer-tests']);
        $app['config']->set('eduksx.archive_offers.enabled', true);
        $app['config']->set('eduksx.role_requests.roles', ['admin']);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.ident_reconciliation.enabled', true);
        $app['config']->set('eduksx.access_state', ['enabled' => true, 'local' => false, 'ident_url' => 'https://ident.example/', 'token' => 'test-token-nur-fuer-tests']);
    }

    protected function defineDatabaseMigrations(): void
    {
        foreach (['mail', 'account-requests', 'settings', 'security'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        MailLog::flush();   // andere Tests ohne die Tabelle merken sich «nicht installiert»
    }

    protected function tearDown(): void
    {
        MailLog::flush();
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_jeder_geplante_befehl_nimmt_seine_angaben_an(): void
    {
        config(['eduksx.federation.routes' => true]);   // erst hier: die Routen der Anmeldung braucht der Zeitplan nicht
        $lines = $this->scheduled();
        config(['eduksx.access_state' => ['enabled' => true, 'local' => true]]);   // lokaler Betrieb statt Ident
        $lines = array_values(array_unique([...$lines, ...$this->scheduled()]));

        $core = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'eduksx:')));
        sort($core);
        $this->assertSame(self::COMMANDS, $core);
        $this->assertCount(count(self::COMMANDS) + 1, $lines, 'dazu nur model:prune für die Ereignis-IDs');

        foreach ($lines as $line) {
            $name = explode(' ', $line)[0];
            $this->assertArrayHasKey($name, Artisan::all(), "Befehl «{$name}» gibt es nicht");
            $command = Artisan::all()[$name];
            $command->mergeApplicationDefinition();
            $input = new StringInput($line);
            $input->bind($command->getDefinition());   // wirft bei unbekannten Optionen und bei Werten für Schalter
            $input->validate();
        }
    }

    public function test_faellige_eintraege_entfernt_der_zeitplan(): void
    {
        foreach ([91, 10] as $days) {
            DB::table('mail_log')->insert(['created_at' => now()->subDays($days), 'kind' => 'X', 'recipient' => 'a***@schule.example', 'status' => 'sent', 'mailer' => 'smtp']);
        }
        mkdir($this->root.'/pakete', 0700, true);
        $old = $this->root.'/pakete/alt'.LogPackage::EXTENSION;
        $fresh = $this->root.'/pakete/neu'.LogPackage::EXTENSION;
        touch($old, now()->subDays(31)->getTimestamp());
        touch($fresh);
        // Klartext-Zwischenstand einer hart abgebrochenen Sicherung
        $leftover = $this->root.'/arbeit/0193a1b2-0000-7000-8000-000000000abc';
        mkdir($leftover, 0700, true);
        file_put_contents($leftover.'/snapshot.sqlite', 'Klartext');
        touch($leftover, now()->subHours(2)->getTimestamp());

        foreach (['eduksx:mailprotokoll', 'eduksx:protokollpaket', 'eduksx:sicherungen', 'eduksx:debug'] as $name) {
            $this->assertSame(0, $this->runScheduled($name), $name);
        }

        $this->assertSame(1, DB::table('mail_log')->count());
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
        $this->assertDirectoryDoesNotExist($leftover);
    }

    private function runScheduled(string $name): int
    {
        $lines = array_values(array_filter($this->scheduled(), fn (string $line): bool => explode(' ', $line)[0] === $name));
        $this->assertCount(1, $lines, $name);

        return $this->app->make(Kernel::class)->call($lines[0]);
    }

    /** @return list<string> Befehle des Zeitplans nach der geltenden Konfiguration, ohne PHP und artisan */
    private function scheduled(): array
    {
        $this->app->forgetInstance(Schedule::class);
        $lines = array_filter(array_map(fn (Event $event): ?string => $event->command, $this->app->make(Schedule::class)->events()));

        return array_values(array_map(fn (string $line): string => (string) preg_replace('/^.*?artisan["\']?\s+/', '', $line), $lines));
    }
}
