<?php

namespace EduKSX\Core\Tests\Feature\Logging;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\Masking;
use EduKSX\Core\Logging\OmitExceptionText;
use EduKSX\Core\Logging\OrganizationDebug;
use EduKSX\Core\Logging\UseEduksxFormat;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Monolog\Level;
use Monolog\LogRecord;
use RuntimeException;
use Throwable;

/** Text von Ausnahmen gehört nicht ins Protokoll (#649, KONZEPT-PROTOKOLLIERUNG §5, §6). Alle Namen sind erfunden. */
final class ExceptionTextTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    private string $logFile;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['history', 'settings', 'security'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->logFile = sys_get_temp_dir().'/eduksx-ausnahme-'.bin2hex(random_bytes(4)).'.log';
        $app['config']->set('logging.channels.app', ['driver' => 'single', 'path' => $this->logFile, 'level' => 'info', 'tap' => [UseEduksxFormat::class]]);
        $app['config']->set('logging.default', 'app');
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    /** @return array<string, mixed> letzter Eintrag */
    private function last(): array
    {
        $lines = file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    }

    private function databaseError(): QueryException
    {
        try {
            DB::transaction(fn () => DB::table('gibt_es_nicht')->insert(['name' => 'Nora Beispielname']));
        } catch (QueryException $e) {
            $this->assertStringContainsString('Beispielname', $e->getMessage(), 'Laravel setzt die Werte ein');

            return $e;
        }
        $this->fail('Fehler erwartet');
    }

    public function test_datenbankfehler_erscheint_ohne_namen(): void
    {
        $e = $this->databaseError();
        report($e);

        $this->assertStringNotContainsString('Beispielname', (string) file_get_contents($this->logFile));
        $entry = $this->last();
        $this->assertSame(QueryException::class, $entry['message']);
        $this->assertSame(QueryException::class, $entry['context']['exception']['class']);
        $this->assertSame($e->getFile().':'.$e->getLine(), $entry['context']['exception']['file']);
        $this->assertSame((string) $e->getCode(), (string) $entry['context']['exception']['code']);
        $this->assertArrayHasKey('previous', $entry['context']['exception']);
    }

    public function test_eigene_meldung_bleibt_ohne_den_text_der_ausnahme(): void
    {
        $e = new RuntimeException('Nora Beispielname fehlt', 0, new LogicException('Zeile Muster'));
        Log::error('Import fehlgeschlagen', ['exception' => $e]);
        $this->assertSame('Import fehlgeschlagen', $this->last()['message']);

        Log::error('Import: '.$e->getMessage().' / '.$e->getPrevious()?->getMessage(), ['lauf' => ['fehler' => $e]]);
        $this->assertSame('Import: [RuntimeException] / [LogicException]', $this->last()['message']);
        $this->assertSame('RuntimeException', $this->last()['context']['lauf']['fehler']['class']);

        Log::error('abc wurde nicht gefunden', ['exception' => new RuntimeException('abc')]);
        $this->assertSame('abc wurde nicht gefunden', $this->last()['message'], 'sehr kurze Texte nur als ganze Meldung');
        Log::error('abcd fehlt', ['exception' => new RuntimeException('abcd')]);
        $this->assertSame('[RuntimeException] fehlt', $this->last()['message']);
        Log::error('ab', ['exception' => new RuntimeException('ab')]);
        $this->assertSame('RuntimeException', $this->last()['message']);
    }

    public function test_ausnahme_als_meldung_ohne_text_und_aufrufliste(): void
    {
        $e = (fn (string $name): Throwable => new RuntimeException("Konto von\n{$name}"))('Nora Beispielname');
        Log::error((string) $e);
        $this->assertSame('RuntimeException in '.$e->getFile().':'.$e->getLine(), $this->last()['message']);

        Log::error("???\nStack trace:\n#0 {main}");
        $this->assertSame('Ausnahme', $this->last()['message']);
    }

    public function test_befristetes_debug_zeigt_den_text_maskiert(): void
    {
        OrganizationDebug::enable(self::ORG, 10, 'Fehlersuche zu einem Fall', new Actor('admin', '0193a1b2-0000-7000-8000-00000000b001'));
        $e = new RuntimeException('Spalte fehlt, Konto nora@example.org');

        report($e);
        $this->assertArrayNotHasKey('message', $this->last()['context']['exception'], 'andere Organisation');

        OrganizationContext::set(self::ORG);
        report($e);
        $this->assertSame('RuntimeException', $this->last()['message']);
        $this->assertSame('Spalte fehlt, Konto '.Masking::MASK, $this->last()['context']['exception']['message']);

        $this->travel(11)->minutes();
        report(new RuntimeException('Spalte fehlt'));
        $this->assertArrayNotHasKey('message', $this->last()['context']['exception'], 'nach Ablauf');
    }

    /** Felder, die den Text der Ausnahme wiederholen, tragen ihn auch nicht (#649). */
    public function test_repeated_exception_text_in_fields_is_omitted(): void
    {
        $e = new RuntimeException('Anna Muster, 4b: doppelter Eintrag');
        $record = (new OmitExceptionText)(new LogRecord(new \DateTimeImmutable, 'test', Level::Error, 'Import', ['exception' => $e, 'error' => $e->getMessage(), 'mehr' => ['hinweis' => 'Zeile 3: '.$e->getMessage()], 'spur' => $e->getTraceAsString(), 'ganz' => (string) $e, 'id' => 7], ['text' => $e->getMessage()]));
        $text = (string) json_encode([$record->message, array_diff_key($record->context, ['exception' => 1]), $record->extra]);
        $this->assertStringNotContainsString('Anna', $text);
        $this->assertSame([RuntimeException::class, 'Zeile 3: [RuntimeException]', '[Aufrufliste]', 7], [$record->context['error'], $record->context['mehr']['hinweis'], $record->context['spur'], $record->context['id']]);
    }

    /** Fehlt die Tabelle der Einstellungen, bricht das Protokollieren keine laufende Transaktion ab (PostgreSQL). */
    public function test_logging_without_settings_table_keeps_the_transaction(): void
    {
        Schema::rename('settings', 'settings_weg');
        OrganizationContext::set(self::ORG);
        Log::error('Import', ['exception' => new RuntimeException('Anna Muster')]);
        $this->assertSame(0, DB::table('settings_weg')->count(), 'die Transaktion läuft weiter');
        $this->assertStringNotContainsString('Anna', (string) file_get_contents($this->logFile));
    }
}
