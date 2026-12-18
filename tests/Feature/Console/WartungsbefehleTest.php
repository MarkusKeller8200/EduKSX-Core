<?php

namespace EduKSX\Core\Tests\Feature\Console;

use EduKSX\Core\Archive\ArchiveOffers;
use EduKSX\Core\Archive\ArchivePackage;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Wartungsbefehle (#99, Bereich Console): Ausgaben und Sonderfälle, die die Tests der Bausteine nicht abdecken –
 * Liste der Archivangebote, fehlende Tabellen, Fristen, Schlüsselpaar und ungültiger Zeitraum des Protokollpakets.
 */
final class WartungsbefehleTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/archive');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    public function test_archivangebote_listet_offene_ohne_zu_aendern(): void
    {
        Storage::fake('local');
        ArchiveOffers::deleteUsing('protocols', fn (array $ids): null => null);
        $offer = app(ArchiveOffers::class)->offer('protocols', 'protocol', ['p1', 'p2'],
            (new ArchivePackage)->addCsv('protokolle.csv', ['id' => 'ID'], [['id' => 'p1'], ['id' => 'p2']]));

        $this->artisan('eduksx:archivangebote', ['--list' => true])
            ->expectsTable(['ID', 'Art', 'Anzahl', 'Angeboten', 'Erinnerungen'], [[$offer->id, 'protocols', 2, $offer->offered_at->toDateString(), 0]])
            ->assertSuccessful();

        $this->assertSame(0, (int) $offer->fresh()?->reminder_count);
        ArchiveOffers::deleteUsing('protocols', null);
    }

    public function test_mailprotokoll_nennt_frist_und_meldet_fehlende_tabelle(): void
    {
        config()->set('eduksx.mail_log.retention_days', 30);
        MailLog::flush();   // Merker aus früheren Tests (Reihenfolge unter Infection) verwerfen
        $this->artisan('eduksx:mailprotokoll')->expectsOutput('Frist: 30 Tage. Mit --prune aufräumen.')->assertSuccessful();

        Schema::drop('mail_log');
        MailLog::flush();
        $this->artisan('eduksx:mailprotokoll', ['--prune' => true])
            ->expectsOutputToContain('Tabelle fehlt')->assertSuccessful();
    }

    public function test_sicherheitsprotokoll_meldet_gebrochene_kette_und_fehlende_tabelle(): void
    {
        SecurityLog::record('test.eins');
        SecurityLog::record('test.zwei');
        $first = DB::table('security_events')->orderBy('id')->value('id');
        DB::table('security_events')->where('id', $first)->update(['action' => 'test.manipuliert']);

        $this->artisan('eduksx:sicherheitsprotokoll', ['--prune' => true])
            ->expectsOutputToContain('Kette gebrochen')->assertFailed();

        Schema::drop('security_events');
        $this->artisan('eduksx:sicherheitsprotokoll')->expectsOutputToContain('Tabelle fehlt')->assertSuccessful();
    }

    public function test_protokollpaket_schluesselpaar_und_ungueltiger_zeitraum(): void
    {
        $this->artisan('eduksx:protokollpaket', ['--keypair' => true])
            ->expectsOutputToContain('EDUKSX_SUPPORT_PUBLIC_KEY=')
            ->expectsOutputToContain('nur beim Support aufbewahren')
            ->assertSuccessful();

        $this->artisan('eduksx:protokollpaket', ['--from' => 'kein Datum'])
            ->expectsOutputToContain('Zeitraum nicht lesbar')
            ->assertExitCode(2);
    }
}
