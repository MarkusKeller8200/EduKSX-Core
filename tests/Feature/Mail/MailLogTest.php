<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;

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

        $overview = $this->withRight();
        $this->assertSame('Testmail', $overview['versendet'][0]['art']);
        $this->assertSame('l***@schule.example', $overview['versendet'][0]['an']);
    }

    /** #390, MV3: Empfänger nur mit eigenem Recht, auch nicht in der Antwort der Schnittstelle. */
    public function test_empfaenger_nur_mit_eigenem_recht(): void
    {
        Mail::to('lea.muster@schule.example')->send(new GeheimeMail);
        $ohne = MailLog::overview();
        $this->assertFalse($ohne['empfaenger']);
        $this->assertSame(['id', 'am', 'art', 'ergebnis', 'weg', 'fehler'], array_keys($ohne['versendet'][0]));

        Gate::define('administration.access', fn (): bool => true);
        $konto = new GenericUser(['id' => 'konto-1']);
        $this->assertStringNotContainsString('schule.example', (string) json_encode(MailLog::overview(50, $konto)), 'Recht im Modul nicht angelegt');
        Gate::define(MailLog::RECIPIENTS, fn (GenericUser $user): bool => $user->getAuthIdentifier() === 'konto-1');
        $this->assertStringNotContainsString('schule.example', (string) json_encode(MailLog::overview(50, new GenericUser(['id' => 'konto-2']))));
        $this->assertStringNotContainsString('schule.example', (string) json_encode(MailLog::overview()));
        $this->actingAs($konto);
        $this->assertTrue(MailLog::overview()['empfaenger']);
        $this->assertSame('l***@schule.example', MailLog::overview()['versendet'][0]['an']);
    }

    /** @return array<string, mixed> */
    private function withRight(): array
    {
        Gate::define(MailLog::RECIPIENTS, fn (): bool => true);

        return MailLog::overview(50, new GenericUser(['id' => 'konto-1']));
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

    /** #214: Fehlertext mit Adresse erscheint weder in der Tabelle noch in der Übersicht. */
    public function test_fehlgeschlagene_mail_im_protokoll_ohne_adresse(): void
    {
        config()->set('eduksx.mail_log.namespaces', ['App\\Mail\\']);
        $job = $this->createMock(Job::class);
        $job->method('payload')->willReturn(['displayName' => 'App\\Mail\\GeheimeMail']);
        $fehler = new TransportException('550 Postfach lea.muster@schule.example unbekannt');

        MailLog::failed(new JobFailed('database', $job, $fehler));

        $row = DB::table('mail_log')->first();
        $this->assertNotNull($row);
        $this->assertSame('TransportException', $row->error);
        $this->assertStringNotContainsString('lea.muster', (string) json_encode((array) $row));
        $this->assertStringNotContainsString('lea.muster', (string) json_encode($this->withRight()));
    }

    /** #214: nur feste Fehlerschlüssel, nie Freitext. */
    public function test_fehlerschluessel_statt_freitext(): void
    {
        $this->assertNull(MailLog::errorKind(null));
        $this->assertSame('RuntimeException', MailLog::errorKind(new RuntimeException('an lea@schule.example')));
        $this->assertSame('TransportException', MailLog::errorKind('Symfony\\Component\\Mailer\\Exception\\TransportException: an lea@schule.example'));
        // Ausnahme ohne Meldung: Text beginnt mit «Klasse in /pfad:12» – nur die Klasse zählt
        $this->assertSame('TransportException', MailLog::errorKind("Symfony\\Component\\Mailer\\Exception\\TransportException in /var/www/vendor/x.php:12\n#0 ..."));
        $this->assertSame(MailLog::UNKNOWN_ERROR, MailLog::errorKind('lea@schule.example konnte nicht zugestellt werden'));
        // erstes Wort einer Meldung (etwa ein Name) wird nie zum Schlüssel; Kurznamen von Ausnahmen bleiben
        $this->assertSame(MailLog::UNKNOWN_ERROR, MailLog::errorKind('Muster konnte nicht erreicht werden'));
        $this->assertSame(MailLog::UNKNOWN_ERROR, MailLog::errorKind('Zustellung an lea@schule.example abgelehnt'));
        $this->assertSame(MailLog::UNKNOWN_ERROR, MailLog::errorKind('App\\Muster: Meldung'));
        $this->assertSame('AuthenticationFailed', MailLog::errorKind('AuthenticationFailed'));
        $this->assertSame('ConnectionError', MailLog::errorKind('ConnectionError'));
        $this->assertSame(MailLog::UNKNOWN_ERROR, MailLog::errorKind(''));
        $this->assertSame(MailLog::UNKNOWN_ERROR, MailLog::errorKind(str_repeat('A', 81)));
    }

    /** #214: Altbestand mit Meldung oder unmaskierter Adresse wird in der Übersicht nie gezeigt. */
    public function test_altbestand_wird_beim_lesen_bereinigt(): void
    {
        DB::table('mail_log')->insert(['created_at' => now(), 'kind' => 'GeheimeMail', 'recipient' => 'Lea.Muster@Schule.example, m***@schule.example',
            'status' => 'failed', 'mailer' => 'smtp', 'error' => 'Zustellung an lea.muster@schule.example abgelehnt']);
        DB::table('mail_log')->insert(['created_at' => now(), 'kind' => 'GeheimeMail', 'recipient' => '–',
            'status' => 'failed', 'mailer' => 'smtp', 'error' => 'TransportException']);

        $versendet = $this->withRight()['versendet'];

        $this->assertSame('–', $versendet[0]['an']);
        $this->assertSame('TransportException', $versendet[0]['fehler']);
        $this->assertSame('l***@schule.example, m***@schule.example', $versendet[1]['an']);
        $this->assertSame(MailLog::UNKNOWN_ERROR, $versendet[1]['fehler']);
        $this->assertStringNotContainsString('lea.muster', mb_strtolower((string) json_encode($versendet)));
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
