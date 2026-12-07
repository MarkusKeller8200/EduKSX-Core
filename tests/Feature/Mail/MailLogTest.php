<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Mail-Protokoll ohne Inhalt (#53), Verhalten wie im Glossary (#463). */
final class MailLogTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('eduksx.mail_log.kinds', ['GeheimeMail' => 'Testmail']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        MailLog::flush();
        if (! Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function ($t) {
                $t->id();
                $t->string('uuid')->unique();
                $t->text('connection');
                $t->text('queue');
                $t->longText('payload');
                $t->longText('exception');
                $t->timestamp('failed_at')->useCurrent();
            });
        }
    }

    public function test_versendete_mail_maskiert_ohne_inhalt_und_betreff(): void
    {
        Mail::to('Lea.Muster@Schule.example')->send(new GeheimeMail);

        $row = DB::table('mail_log')->first();
        $this->assertNotNull($row);
        $this->assertSame('GeheimeMail', $row->kind);
        $this->assertSame('l***@schule.example', $row->recipient);
        $this->assertSame('sent', $row->status);
        $this->assertSame('array', $row->mailer);
        $this->assertSame(['id', 'created_at', 'kind', 'recipient', 'status', 'mailer', 'error'], array_keys((array) $row));
        $stored = json_encode((array) $row);
        $this->assertStringNotContainsString('Vertraulicher Betreff', (string) $stored);
        $this->assertStringNotContainsString('Geheimer Inhalt', (string) $stored);

        $overview = MailLog::overview();
        $this->assertSame('Testmail', $overview['versendet'][0]['art']);
        $this->assertSame('l***@schule.example', $overview['versendet'][0]['an']);
    }

    public function test_fehlgeschlagene_mail_nur_mit_art_des_fehlers(): void
    {
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Mail\\GeheimeMail', 'data' => []]),
            'exception' => "Symfony\\Component\\Mailer\\Exception\\TransportException: Verbindung zu lea@schule.example abgelehnt\n#0 ...",
            'failed_at' => now()]);
        $andere = (string) Str::uuid();
        DB::table('failed_jobs')->insert(['uuid' => $andere, 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\Irgendwas']), 'exception' => 'X', 'failed_at' => now()]);

        $overview = MailLog::overview();
        $this->assertCount(1, $overview['fehlgeschlagen']);
        $this->assertSame('TransportException', $overview['fehlgeschlagen'][0]['fehler']);
        $this->assertStringNotContainsString('lea@schule.example', (string) json_encode($overview));
        $this->assertTrue(MailLog::isFailedMail($uuid));
        $this->assertFalse(MailLog::isFailedMail($andere));
    }

    public function test_frist_90_tage_und_befehl(): void
    {
        DB::table('mail_log')->insert(['created_at' => now()->subDays(91), 'kind' => 'X', 'recipient' => 'a***@b.ch', 'status' => 'sent', 'mailer' => 'smtp']);
        DB::table('mail_log')->insert(['created_at' => now()->subDays(10), 'kind' => 'X', 'recipient' => 'a***@b.ch', 'status' => 'sent', 'mailer' => 'smtp']);

        $this->artisan('eduksx:mailprotokoll', ['--prune' => true])->expectsOutputToContain('1 Eintrag')->assertSuccessful();
        $this->assertSame(1, DB::table('mail_log')->count());
    }

    public function test_ohne_tabelle_stoert_nichts(): void
    {
        Schema::drop('mail_log');
        MailLog::flush();

        Mail::to('a@b.example')->send(new GeheimeMail);
        $this->assertFalse(MailLog::installed());
    }

    public function test_status_nur_sent_oder_failed(): void
    {
        $this->expectException(QueryException::class);
        // eigene Teil-Transaktion: unter PostgreSQL bricht der Fehler sonst die Testtransaktion ab
        DB::transaction(fn () => DB::table('mail_log')->insert(['created_at' => now(), 'kind' => 'X', 'recipient' => 'a', 'status' => 'gelesen', 'mailer' => 'smtp']));
    }

    public function test_datenklassen_fuer_alle_spalten(): void
    {
        foreach (Schema::getColumnListing('mail_log') as $column) {
            $this->assertTrue(DataClasses::has('mail_log', $column), $column);
        }
    }
}

final class GeheimeMail extends Mailable
{
    public function build(): self
    {
        return $this->subject('Vertraulicher Betreff')->html('<p>Geheimer Inhalt</p>');
    }
}
