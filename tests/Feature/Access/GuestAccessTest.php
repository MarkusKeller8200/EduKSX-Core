<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Access\GuestSession;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * Zugang ohne Konto per Link und Einmalcode (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», #149). Jeder Test nennt
 * die Regel bzw. den Entscheid, den er belegt (R35). Nur erfundene Daten.
 */
final class GuestAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    private const SCOPES = ['transition' => 't-2027', 'sending_organization' => 'so-1', 'transition_class' => 'tc-6a'];

    /** Zugangscode mit richtigem Prüfzeichen, den es nicht gibt. */
    private const WRONG = '0000000000000';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/guest-access');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.guest_access.enabled', true);
        $app['config']->set('eduksx.guest_access.hash_key', str_repeat('k', 40));
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function later(int $seconds): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addSeconds($seconds));
    }

    /** @return array{id: string, token: string} */
    private static function issue(int $days = 30, bool $singleUse = false, string $organization = self::ORG, bool $codeOnDemand = false): array
    {
        return GuestAccess::issue($organization, 'transition.teacher', 'transition.teacher', self::SCOPES,
            CarbonImmutable::now('UTC')->addDays($days), 'uebertritt-2027', GuestAccess::MAIL, $singleUse, $codeOnDemand);
    }

    private static function open(array $access): GuestSession
    {
        $code = GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        self::assertIsString($code);
        $session = GuestAccess::redeem($access['token'], $code);
        self::assertInstanceOf(GuestSession::class, $session);

        return $session;
    }

    /** E103: Anmeldung mit Zugangscode in zwei Schritten (Zugangscode, dann Einmalcode mit Bestätigung); null bei Fehler. */
    private static function letterSession(array $access, string $letter, string $channel = GuestAccess::MAIL): ?GuestSession
    {
        self::later(61);
        $step = GuestAccess::verifyAccessCode($access['token'], $letter, $channel);

        return $step === null ? null : GuestAccess::redeem($access['token'], self::draw($step), $step['challenge']);
    }

    /** @param  array{code_id: string}  $step */
    private static function draw(array $step): string
    {
        $code = GuestAccess::draw($step['code_id']);
        self::assertIsString($code);

        return $code;
    }

    /** E38: Der Zugang trägt Funktionsrolle und Geltungsbereiche wie eine Zuweisung; die Sitzung nennt beides. */
    public function test_redeem_starts_a_session_with_role_and_scopes(): void
    {
        $access = self::issue();
        $session = self::open($access);

        $this->assertSame($access['id'], $session->accessId);
        $this->assertSame(self::ORG, $session->organizationId);
        $this->assertSame('transition.teacher', $session->functionRole);
        $this->assertEquals(self::SCOPES, $session->scopes);
        $this->assertSame('transition.teacher', $session->purpose);
        $this->assertEquals($session, GuestAccess::session($session->id));
    }

    /** E44: In der Datenbank und im Sicherheitsprotokoll steht weder der Link noch der Code im Klartext. */
    public function test_only_hashes_are_stored(): void
    {
        $access = self::issue();
        $code = GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        GuestAccess::redeem($access['token'], 'FALSCH00');
        GuestAccess::redeem($access['token'], (string) $code);

        $dump = json_encode([
            DB::table('guest_accesses')->get(), DB::table('guest_access_codes')->get(),
            DB::table('guest_access_sessions')->get(), DB::table('security_events')->get(),
        ], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($access['token'], $dump);
        $this->assertStringNotContainsString(substr($access['token'], strlen(GuestAccess::TOKEN_PREFIX)), $dump);
        $this->assertStringNotContainsString((string) $code, $dump);
        $this->assertSame(64, strlen((string) DB::table('guest_accesses')->value('token_hash')));
        $this->assertSame(
            ['guest_access.issued', 'guest_access.code_issued', 'guest_access.failed', 'guest_access.redeemed'],
            DB::table('security_events')->orderBy('id')->pluck('action')->all(),
        );
    }

    /** E44: Link und Code gehen über verschiedene Kanäle; derselbe Kanal wird abgewiesen. */
    public function test_code_never_uses_the_channel_of_the_link(): void
    {
        $access = self::issue();

        $this->expectException(InvalidArgumentException::class);
        GuestAccess::code(self::ORG, $access['id'], GuestAccess::MAIL);
    }

    /** E70: Auf Anforderung in der laufenden Anmeldung darf der Code über den Kanal des Links gehen; er gilt höchstens 10 Minuten. */
    public function test_code_on_demand_may_use_the_channel_of_the_link(): void
    {
        config(['eduksx.guest_access.code_ttl' => 900]);
        $this->assertNull(GuestAccess::requestCode(self::issue()['token'], GuestAccess::MAIL), 'nur für Zugänge mit Code auf Anforderung');
        $access = self::issue(codeOnDemand: true);
        $requested = GuestAccess::requestCode($access['token'], GuestAccess::MAIL);

        $this->assertSame($access['id'], $requested['id'] ?? null);
        $this->assertSame(self::ORG, $requested['organization_id'] ?? null);
        $this->assertSame('2026-12-18 08:10:00', DB::table('guest_access_codes')->value('expires_at'));
        $this->assertNull(GuestAccess::requestCode($access['token'], GuestAccess::MAIL), 'kein zweiter Code in derselben Minute');
        $this->assertNull(GuestAccess::requestCode('eduksx_ga_unbekannt', GuestAccess::MAIL));
        $this->assertNotNull($requested);
        $code = self::draw($requested);
        $this->assertNull(GuestAccess::redeem($access['token'], $code), 'nur mit der Bestätigung aus der Anmeldung');
        $this->assertNotNull(GuestAccess::redeem($access['token'], $code, $requested['challenge']));
        $this->assertStringNotContainsString($code, (string) json_encode(DB::table('security_events')->get()));
        $this->assertStringNotContainsString($access['token'], (string) json_encode(DB::table('security_events')->get()));

        self::later(61);
        GuestAccess::lock(self::ORG, $access['id']);
        $this->assertNull(GuestAccess::requestCode($access['token'], GuestAccess::MAIL));
        GuestAccess::unlock(self::ORG, $access['id']);
        GuestAccess::revoke(self::ORG, $access['id']);
        self::later(61);
        $this->assertNull(GuestAccess::requestCode($access['token'], GuestAccess::MAIL));
    }

    /** E54, E70: Eine Bestätigung ohne Funktionsrolle braucht immer zwei Kanäle, auch auf Anforderung. */
    public function test_confirmation_always_needs_two_channels(): void
    {
        $access = GuestAccess::issue(self::ORG, 'access.first_admin', null, [], CarbonImmutable::now('UTC')->addDays(14), null, GuestAccess::MAIL, true, true);

        $this->assertNull(GuestAccess::requestCode($access['token'], GuestAccess::MAIL));
        $this->assertIsArray(GuestAccess::requestCode($access['token'], GuestAccess::SMS));
    }

    /** R13, E44: Ein Zugang ist immer befristet und gilt höchstens 90 Tage; die Einstellung kann nur kürzen. */
    public function test_access_is_limited_to_ninety_days(): void
    {
        $this->assertNotSame('', self::issue(90)['id']);
        config(['eduksx.guest_access.max_days' => 400]);
        try {
            self::issue(91);
            $this->fail('91 Tage dürfen nicht möglich sein.');
        } catch (InvalidArgumentException) {
        }
        config(['eduksx.guest_access.max_days' => 14]);
        $this->expectException(InvalidArgumentException::class);
        self::issue(15);
    }

    /** R13: Ein Zugang in der Vergangenheit wird nicht ausgestellt. */
    public function test_access_needs_a_future_end(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GuestAccess::issue(self::ORG, 'transition.teacher', 'transition.teacher', self::SCOPES, CarbonImmutable::now('UTC')->subMinute(), 'uebertritt-2027', GuestAccess::MAIL);
    }

    /** E38, E49: Mit Funktionsrolle sind Geltungsbereich und Grundlage Pflicht; unbekannte Rollen und Typen werden abgewiesen. */
    public function test_role_needs_scope_and_basis(): void
    {
        $until = CarbonImmutable::now('UTC')->addDays(10);
        $cases = [
            ['transition.teacher', [], 'uebertritt-2027'],
            ['transition.teacher', self::SCOPES, null],
            ['transition.teacher', self::SCOPES, ' '],
            ['transition.teacher', self::SCOPES, 'mit Leerzeichen'],
            ['transition.teacher', self::SCOPES, 'name@schule.example'],
            ['transition.teacher', ['organization' => self::ORG], 'uebertritt-2027'],
            ['transition.teacher', ['site' => 'site-nord', 'level' => 'cycle-3'], 'uebertritt-2027'],
            ['transition.teacher', ['unbekannt' => 'x'], 'uebertritt-2027'],
            ['transition', self::SCOPES, 'uebertritt-2027'],
            ['gibt.es_nicht', self::SCOPES, 'uebertritt-2027'],
            [null, self::SCOPES, null],
            [null, [], 'uebertritt-2027'],
        ];
        foreach ($cases as $index => [$role, $scopes, $basis]) {
            try {
                GuestAccess::issue(self::ORG, 'transition.teacher', $role, $scopes, $until, $basis, GuestAccess::MAIL);
                $this->fail("Fall {$index} hätte abgewiesen werden müssen.");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, DB::table('guest_accesses')->count());
    }

    /** E44: Ein Code gilt genau einmal; eine zweite Sitzung braucht einen neuen Code. */
    public function test_code_is_consumed_once(): void
    {
        $access = self::issue();
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);

        $this->assertNotNull(GuestAccess::redeem($access['token'], $code));
        $this->assertNull(GuestAccess::redeem($access['token'], $code));
        $this->assertSame(1, DB::table('guest_access_sessions')->count());
    }

    /** E71: Ein Zugangscode aus dem Brief gilt mehrfach bis zur Frist; gespeichert ist nur sein Hash. */
    public function test_access_code_opens_several_sessions_until_the_deadline(): void
    {
        $access = self::issue(30);
        $code = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);

        $this->assertSame(GuestAccess::ACCESS_CODE_LENGTH, strlen($code));
        $this->assertNotNull(self::letterSession($access, $code));
        self::later(86400 * 20);
        $this->assertNotNull(self::letterSession($access, $code));
        $this->assertSame(2, DB::table('guest_access_sessions')->count());
        $this->assertNull(DB::table('guest_access_codes')->where('reusable', true)->value('consumed_at'));
        $this->assertNotSame($code, DB::table('guest_access_codes')->where('reusable', true)->value('code_hash'));

        self::later(86400 * 11);
        $this->assertNull(self::letterSession($access, $code));
    }

    /** E71: Ein Zugangscode geht nur per Brief oder persönlich hinaus, nie über den Kanal des Links, nie ohne Funktionsrolle. */
    public function test_access_code_needs_letter_or_handover(): void
    {
        $access = self::issue();
        foreach ([GuestAccess::MAIL, GuestAccess::SMS, GuestAccess::PHONE] as $channel) {
            try {
                GuestAccess::accessCode(self::ORG, $access['id'], $channel);
                $this->fail('Kanal '.$channel.' wurde angenommen.');
            } catch (InvalidArgumentException) {
            }
        }
        $letter = GuestAccess::issue(self::ORG, 'transition.parent', 'transition.teacher', self::SCOPES,
            CarbonImmutable::now('UTC')->addDays(30), 'uebertritt-2027', GuestAccess::LETTER);
        $bare = GuestAccess::issue(self::ORG, 'admin.confirm', null, [], CarbonImmutable::now('UTC')->addDays(5), null, GuestAccess::MAIL, true);
        foreach ([[$letter['id'], GuestAccess::LETTER], [$bare['id'], GuestAccess::LETTER], [self::issue(30, true)['id'], GuestAccess::IN_PERSON]] as [$id, $channel]) {
            try {
                GuestAccess::accessCode(self::ORG, $id, $channel);
                $this->fail('Zugangscode wurde ausgestellt.');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, DB::table('guest_access_codes')->count());
        $this->assertNotNull(GuestAccess::accessCode(self::ORG, $letter['id'], GuestAccess::IN_PERSON));
    }

    /** E71: Ein Zugangscode lässt sich auch bei gesperrtem Zugang ersetzen; die Sperre bleibt, bis die Verwaltung entsperrt. */
    public function test_access_code_can_be_replaced_while_locked(): void
    {
        $access = self::issue();
        $sms = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        $old = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $this->assertNull(GuestAccess::redeem($access['token'], $sms), 'der Einmalcode verfällt mit dem Zugangscode');
        $this->assertNull(GuestAccess::accessCode('018f0000-0000-7000-8000-00000000ffff', $access['id'], GuestAccess::LETTER));

        $this->assertTrue(GuestAccess::lock(self::ORG, $access['id']));
        $new = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $this->assertNull(self::letterSession($access, $new), 'die Sperre bleibt');
        $this->assertTrue(GuestAccess::unlock(self::ORG, $access['id']));
        GuestAccess::purge();
        $this->assertNull(self::letterSession($access, $old));
        $this->assertNotNull(self::letterSession($access, $new));
    }

    /** E71: Solange ein Zugangscode gilt, gibt es keine Einmalcodes; wer nur den Link hat, verdrängt ihn nicht. */
    public function test_access_code_is_not_displaced_by_one_time_codes(): void
    {
        $access = self::issue(codeOnDemand: true);
        $code = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        self::later(120);

        $this->assertNull(GuestAccess::requestCode($access['token'], GuestAccess::MAIL));
        $this->assertNull(GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS));
        $this->assertNotNull(self::letterSession($access, $code));
    }

    /** E71, R13: Fehlversuche sperren den Zugang auch beim Zugangscode; danach gilt auch der richtige Code nicht. */
    public function test_access_code_locks_after_failed_attempts(): void
    {
        config(['eduksx.guest_access.lock_after' => 3]);
        $access = self::issue();
        $code = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        foreach ([1, 2, 3] as $n) {
            $this->assertNull(GuestAccess::verifyAccessCode($access['token'], self::WRONG, GuestAccess::SMS), "Versuch {$n}");
        }

        $this->assertNotNull(DB::table('guest_accesses')->value('locked_at'));
        $this->assertNull(self::letterSession($access, $code));
        $this->assertTrue(GuestAccess::unlock(self::ORG, $access['id']));
        $this->assertNotNull(self::letterSession($access, $code));
    }

    /** E71, E56: Ein neuer Zugangscode ersetzt den alten und beendet laufende Sitzungen; Widerruf beendet beides. */
    public function test_new_access_code_replaces_the_old_one(): void
    {
        $access = self::issue();
        $old = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $session = self::letterSession($access, $old);
        $this->assertNotNull($session);

        $new = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $this->assertNull(GuestAccess::session($session->id, self::ORG));
        $this->assertNull(self::letterSession($access, $old));
        $this->assertNotNull(self::letterSession($access, $new));

        $this->assertTrue(GuestAccess::revoke(self::ORG, $access['id']));
        $this->assertNull(self::letterSession($access, $new));
    }

    /** E103: Der Zugangscode allein öffnet keine Sitzung; der Versuch steht im Protokoll, zählt ohne begonnene Anmeldung aber nicht (F145 d). */
    public function test_access_code_alone_is_refused(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);

        $this->assertNull(GuestAccess::redeem($access['token'], $letter));
        $this->assertSame(0, DB::table('guest_access_sessions')->count());
        $this->assertSame(0, (int) DB::table('guest_accesses')->value('failed_attempts'));
        $this->assertStringContainsString('"counted":"no"', (string) DB::table('security_events')->where('action', 'guest_access.failed')->value('details'));
    }

    /** E103: Zugangscode und Einmalcode über den zweiten Kanal öffnen die Sitzung; der Einmalcode gilt nur kurz und einmal. */
    public function test_access_code_and_one_time_code_open_a_session(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $step = GuestAccess::verifyAccessCode($access['token'], strtolower($letter), GuestAccess::SMS);
        $this->assertNotNull($step);
        $this->assertSame($access['id'], $step['id']);
        $code = self::draw($step);
        $this->assertSame(GuestAccess::CODE_LENGTH, strlen($code));
        $this->assertStringStartsWith(GuestAccess::CHALLENGE_PREFIX, $step['challenge']);
        $row = DB::table('guest_access_codes')->whereNotNull('challenge_hash')->first();
        $this->assertNotNull($row);
        $this->assertSame('sms', $row->channel);
        $this->assertNotSame($step['challenge'], $row->challenge_hash);
        $ttl = CarbonImmutable::now('UTC')->diffInSeconds(CarbonImmutable::parse((string) $row->expires_at, 'UTC'));
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(GuestAccess::ON_DEMAND_TTL, $ttl);

        $session = GuestAccess::redeem($access['token'], $code, $step['challenge']);
        $this->assertNotNull($session);
        $this->assertSame(0, (int) DB::table('guest_accesses')->value('failed_attempts'));
        $this->assertNull(GuestAccess::redeem($access['token'], $code, $step['challenge']), 'einmal');
        $logged = DB::table('security_events')->where('action', 'guest_access.redeemed')->value('details');
        $this->assertStringContainsString('second_factor', (string) $logged);
        $this->assertStringNotContainsString($code, (string) DB::table('security_events')->pluck('details')->implode(' '));
    }

    /** E103: Der Einmalcode gilt nur mit der Bestätigung aus demselben Schritt; wer nur das Postfach hat, kommt nicht hinein. */
    public function test_one_time_code_needs_the_challenge(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $step = GuestAccess::verifyAccessCode($access['token'], $letter, GuestAccess::MAIL);
        $this->assertNotNull($step);
        $code = self::draw($step);

        $this->assertNull(GuestAccess::redeem($access['token'], $code));
        $this->assertNull(GuestAccess::redeem($access['token'], $code, GuestAccess::CHALLENGE_PREFIX.'falsch'));
        $this->assertSame(0, (int) DB::table('guest_accesses')->value('failed_attempts'), 'ohne Bestätigung zählt kein Versuch (F145 d)');
        $this->assertSame(0, (int) DB::table('guest_access_codes')->whereNotNull('challenge_hash')->value('attempts'));
        $this->assertNull(GuestAccess::redeem($access['token'], 'FALSCH00', $step['challenge']));
        $this->assertSame(1, (int) DB::table('guest_accesses')->value('failed_attempts'), 'mit der Bestätigung zählt er');
        $this->assertNotNull(GuestAccess::redeem($access['token'], $code, $step['challenge']));
    }

    /** E103 b: Der Einmalcode geht nur per E-Mail oder SMS, nie per Brief, Telefon oder persönlich; ein falscher Zugangscode gibt keinen. */
    public function test_one_time_code_uses_a_second_channel(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::IN_PERSON);
        foreach ([[GuestAccess::LETTER, $letter], [GuestAccess::IN_PERSON, $letter], [GuestAccess::PHONE, $letter], [GuestAccess::IN_PERSON, self::WRONG]] as [$channel, $given]) {
            try {
                GuestAccess::verifyAccessCode($access['token'], $given, $channel);
                $this->fail('Kanal '.$channel.' wurde angenommen.');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertNull(GuestAccess::verifyAccessCode($access['token'], self::WRONG, GuestAccess::MAIL));
        $this->assertSame(0, DB::table('guest_access_codes')->whereNotNull('challenge_hash')->count());
        $this->assertSame(1, (int) DB::table('guest_accesses')->value('failed_attempts'));
        $this->assertNotNull(GuestAccess::verifyAccessCode($access['token'], $letter, GuestAccess::SMS));
    }

    /** E103, R13: Fehlversuche beider Codes zählen auf dieselbe Sperre. */
    public function test_failed_attempts_of_both_codes_lock_the_access(): void
    {
        config(['eduksx.guest_access.lock_after' => 3]);
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $this->assertNull(GuestAccess::verifyAccessCode($access['token'], self::WRONG, GuestAccess::MAIL));
        $step = GuestAccess::verifyAccessCode($access['token'], $letter, GuestAccess::MAIL);
        $this->assertNotNull($step);
        $this->assertNull(GuestAccess::redeem($access['token'], 'FALSCH00', $step['challenge']));
        $this->assertNull(GuestAccess::redeem($access['token'], 'FALSCH01', $step['challenge']));

        $this->assertNotNull(DB::table('guest_accesses')->value('locked_at'));
        $this->assertNull(GuestAccess::draw($step['code_id']), 'nach der Sperre entsteht kein Code mehr');
    }

    /** E103 f: Eltern ohne E-Mail und SMS erhalten den Einmalcode von der Verwaltung persönlich oder am Telefon, nur mit Zugangscode. */
    public function test_handover_code_needs_the_access_code(): void
    {
        $access = self::issue();
        $this->assertNull(GuestAccess::handoverCode(self::ORG, $access['id'], GuestAccess::PHONE), 'ohne Zugangscode keine Übergabe');
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        foreach ([GuestAccess::MAIL, GuestAccess::SMS, GuestAccess::LETTER] as $channel) {
            try {
                GuestAccess::handoverCode(self::ORG, $access['id'], $channel);
                $this->fail('Kanal '.$channel.' wurde angenommen.');
            } catch (InvalidArgumentException) {
            }
        }
        $code = (string) GuestAccess::handoverCode(self::ORG, $access['id'], GuestAccess::PHONE);
        $this->assertSame(GuestAccess::CODE_LENGTH, strlen($code));

        $this->assertNull(GuestAccess::redeem($access['token'], $code), 'nie ohne Zugangscode');
        $this->assertNull(GuestAccess::redeem($access['token'], $code, GuestAccess::CHALLENGE_PREFIX.'x'));
        $this->assertNull(GuestAccess::redeemHandover($access['token'], self::WRONG, $code));
        $this->assertSame(1, (int) DB::table('guest_accesses')->value('failed_attempts'));
        $session = GuestAccess::redeemHandover($access['token'], $letter, $code);
        $this->assertNotNull($session);
        $this->assertNull(GuestAccess::redeemHandover($access['token'], $letter, $code), 'einmal');
        $this->assertStringContainsString('handover', (string) DB::table('security_events')->where('action', 'guest_access.redeemed')->value('details'));
    }

    /** E103 f: Der übergebene Einmalcode gilt nur kurz; ein Code aus dem ersten Schritt lässt sich nicht als Übergabe einlösen. */
    public function test_handover_code_expires_and_is_separate(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $code = (string) GuestAccess::handoverCode(self::ORG, $access['id'], GuestAccess::IN_PERSON);
        self::later(901);
        $this->assertNull(GuestAccess::redeemHandover($access['token'], $letter, $code));

        $step = GuestAccess::verifyAccessCode($access['token'], $letter, GuestAccess::MAIL);
        $this->assertNotNull($step);
        $code = self::draw($step);
        $this->assertNull(GuestAccess::redeemHandover($access['token'], $letter, $code));
        $this->assertNotNull(GuestAccess::redeem($access['token'], $code, $step['challenge']));
    }

    /** E103: Ein neuer Zugangscode macht einen begonnenen Schritt ungültig (Verlust des Briefs). */
    public function test_new_access_code_ends_a_started_step(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $step = GuestAccess::verifyAccessCode($access['token'], $letter, GuestAccess::MAIL);
        $this->assertNotNull($step);
        GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);

        $this->assertNull(GuestAccess::draw($step['code_id']));
    }

    /** E44: Der Verbrauch ist atomar: Ist der Code zwischen Vergleich und Verbrauch schon verbraucht, entsteht keine Sitzung. */
    public function test_consumed_code_never_opens_a_second_session(): void
    {
        $access = self::issue();
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        DB::table('guest_access_codes')->update(['consumed_at' => '2026-12-18 08:00:00']);

        $this->assertNull(GuestAccess::redeem($access['token'], $code));
        $this->assertSame(0, DB::table('guest_access_sessions')->count());
    }

    /** E44: Ein Code gilt nur kurz; ein neuer Code macht den alten ungültig. */
    public function test_code_expires_and_is_replaced(): void
    {
        $access = self::issue();
        $first = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        $this->assertNull(GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS), 'kein zweiter Code in derselben Minute');
        self::later(61);
        $second = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);

        $this->assertNull(GuestAccess::redeem($access['token'], $first));
        self::later(601);
        $this->assertNull(GuestAccess::redeem($access['token'], $second));
    }

    /** E44: Je Zugang gibt es in 24 Stunden nur eine begrenzte Zahl Codes. */
    public function test_codes_per_day_are_limited(): void
    {
        config(['eduksx.guest_access.codes_per_day' => 3]);
        $access = self::issue();
        foreach ([1, 2, 3] as $n) {
            $this->assertIsString(GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS), "Code {$n}");
            self::later(61);
        }

        $this->assertNull(GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS));
    }

    /** R13: Nach zu vielen Fehlversuchen ist der Zugang gesperrt, auch mit dem richtigen Code; die Verwaltung entsperrt. */
    public function test_access_locks_after_failed_attempts(): void
    {
        config(['eduksx.guest_access.lock_after' => 3]);
        $access = self::issue();
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        foreach ([1, 2, 3] as $n) {
            $this->assertNull(GuestAccess::redeem($access['token'], 'FALSCH0'.$n));
        }

        $this->assertNotNull(DB::table('guest_accesses')->value('locked_at'));
        $this->assertNull(GuestAccess::redeem($access['token'], $code));
        $this->assertNull(GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS));

        $this->assertTrue(GuestAccess::unlock(self::ORG, $access['id']));
        $this->assertSame(0, (int) DB::table('guest_accesses')->value('failed_attempts'));
        self::later(61);
        self::open($access);
    }

    /** R13: Je Code zählen die Versuche; nach der Grenze gilt auch der richtige Code nicht mehr. */
    public function test_attempts_per_code_are_limited(): void
    {
        config(['eduksx.guest_access.code_attempts' => 2, 'eduksx.guest_access.lock_after' => 50]);
        $access = self::issue();
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        GuestAccess::redeem($access['token'], 'FALSCH01');
        GuestAccess::redeem($access['token'], 'FALSCH02');

        $this->assertNull(GuestAccess::redeem($access['token'], $code));
        $this->assertSame(2, (int) DB::table('guest_access_codes')->value('attempts'));
    }

    /** R13, E56: Widerruf und Sperre beenden laufende Sitzungen sofort. */
    public function test_revoke_and_lock_end_running_sessions(): void
    {
        $revoked = self::issue();
        $session = self::open($revoked);
        $this->assertTrue(GuestAccess::revoke(self::ORG, $revoked['id']));
        $this->assertNull(GuestAccess::session($session->id));
        $this->assertFalse(GuestAccess::revoke(self::ORG, $revoked['id']));
        $this->assertNull(GuestAccess::code(self::ORG, $revoked['id'], GuestAccess::SMS));

        $locked = self::issue();
        $session = self::open($locked);
        $this->assertTrue(GuestAccess::lock(self::ORG, $locked['id']));
        $this->assertNull(GuestAccess::session($session->id));
        $this->assertTrue(GuestAccess::unlock(self::ORG, $locked['id']));
        $this->assertNull(GuestAccess::session($session->id), 'eine frühere Sitzung lebt nach dem Entsperren nicht wieder auf');
    }

    /** R13: Der Ablauf des Zugangs gilt auch für eine laufende Sitzung; eine Sitzung dauert nie länger als der Zugang. */
    public function test_expiry_ends_running_sessions(): void
    {
        $access = GuestAccess::issue(self::ORG, 'transition.teacher', 'transition.teacher', self::SCOPES,
            CarbonImmutable::now('UTC')->addMinutes(20), 'uebertritt-2027', GuestAccess::MAIL);
        $session = self::open($access);

        $this->assertSame('2026-12-18 08:20:00', $session->expiresAt->format('Y-m-d H:i:s'));
        self::later(19 * 60);
        $this->assertNotNull(GuestAccess::session($session->id));
        self::later(61);
        $this->assertNull(GuestAccess::session($session->id));
        $this->assertNull(GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS));
    }

    /** R13: Eine Sitzung endet nach Untätigkeit, nach der längsten Dauer und beim Abmelden. */
    public function test_session_ends_by_idle_maximum_and_logout(): void
    {
        config(['eduksx.guest_access.session_idle' => 600, 'eduksx.guest_access.session_max' => 1500]);
        $access = self::issue();

        $idle = self::open($access);
        self::later(601);
        $this->assertNull(GuestAccess::session($idle->id));

        self::later(61);
        $long = self::open($access);
        foreach ([1, 2, 3] as $n) {
            self::later(480);
            $this->assertNotNull(GuestAccess::session($long->id), "Abfrage {$n}");
        }
        self::later(120);
        $this->assertNull(GuestAccess::session($long->id));

        self::later(61);
        $logout = self::open($access);
        GuestAccess::end($logout->id);
        $this->assertNull(GuestAccess::session($logout->id));
    }

    /** E54: Ein einmaliger Zugang ohne Funktionsrolle (Bestätigung) lässt sich genau einmal einlösen und gibt keine Rechte. */
    public function test_single_use_confirmation_without_role(): void
    {
        $access = GuestAccess::issue(self::ORG, 'access.first_admin', null, [], CarbonImmutable::now('UTC')->addDays(14), null, GuestAccess::LETTER, true);
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::MAIL);
        $session = GuestAccess::redeem($access['token'], $code);

        $this->assertNotNull($session);
        $this->assertNull($session->functionRole);
        $this->assertSame([], $session->scopes);
        self::later(61);
        $this->assertNull(GuestAccess::code(self::ORG, $access['id'], GuestAccess::MAIL));
        $this->assertNotNull(DB::table('guest_accesses')->value('used_at'));
    }

    /** R22: Ein Link gilt nur für seinen Zugang; ein Code eines anderen Zugangs öffnet ihn nicht. */
    public function test_code_of_another_access_does_not_match(): void
    {
        $one = self::issue();
        $two = self::issue(organization: self::OTHER);
        $code = (string) GuestAccess::code(self::OTHER, $two['id'], GuestAccess::SMS);
        GuestAccess::code(self::ORG, $one['id'], GuestAccess::SMS);

        $this->assertNull(GuestAccess::redeem($one['token'], $code));
        $session = GuestAccess::redeem($two['token'], $code);
        $this->assertSame(self::OTHER, $session?->organizationId);
    }

    /** R34: Unbekannte oder missgebildete Links, Codes und Sitzungen geben nichts frei. */
    public function test_unknown_input_gives_nothing(): void
    {
        $access = self::issue();
        GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);

        $this->assertNull(GuestAccess::redeem('eduksx_ga_unbekannt', 'ABCDEFGH'));
        $this->assertNull(GuestAccess::redeem('', ''));
        $this->assertNull(GuestAccess::redeem(str_repeat('x', 5000), str_repeat('9', 5000)));
        $this->assertNull(GuestAccess::session('keine-uuid'));
        $this->assertNull(GuestAccess::session('0193a1b2-0000-7000-8000-00000000ffff'));
        $this->assertNull(GuestAccess::code(self::ORG, '0193a1b2-0000-7000-8000-00000000ffff', GuestAccess::SMS));
        $this->assertFalse(GuestAccess::revoke(self::ORG, 'keine-uuid'));
        $this->assertSame(0, (int) DB::table('guest_accesses')->value('failed_attempts'), 'ein fremder Link zählt nicht gegen diesen Zugang');
    }

    /** E44: Die Eingabe des Codes verzeiht Kleinbuchstaben, Leerzeichen, Striche und verwechselbare Zeichen. */
    public function test_code_input_is_normalized(): void
    {
        $this->assertSame('0123ABCD', GuestAccess::normalize(' o12 3-ab cd '));
        $this->assertSame('1100', GuestAccess::normalize('ILoO'));

        $access = self::issue();
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        $this->assertMatchesRegularExpression('/^['.GuestAccess::CODE_ALPHABET.']{8}$/', $code);
        $this->assertNotNull(GuestAccess::redeem($access['token'], strtolower(substr($code, 0, 4)).' - '.substr($code, 4)));
    }

    /** R13: Beim Abschluss enden alle Zugänge eines Zwecks, nur in der eigenen Organisation. */
    public function test_revoke_purpose_closes_all_accesses_of_the_organization(): void
    {
        $one = self::issue();
        self::issue();
        $foreign = self::issue(organization: self::OTHER);
        $session = self::open($one);

        $this->assertSame(2, GuestAccess::revokePurpose(self::ORG, 'transition.teacher'));
        $this->assertNull(GuestAccess::session($session->id));
        $this->assertIsString(GuestAccess::code(self::OTHER, $foreign['id'], GuestAccess::SMS));
    }

    /** E44: Abgelaufene und widerrufene Zugänge werden nach der Frist samt Codes und Sitzungen gelöscht. */
    public function test_purge_removes_old_accesses(): void
    {
        $old = self::issue(5);
        self::open($old);
        $keep = self::issue(60);
        self::later(40 * 86400);

        $this->assertSame(1, GuestAccess::purge());
        $this->assertSame([$keep['id']], DB::table('guest_accesses')->pluck('id')->all());
        $this->assertSame(0, DB::table('guest_access_codes')->count());
        $this->assertSame(0, DB::table('guest_access_sessions')->count());
    }

    /** R22: Verwaltet wird ein Zugang nur in seiner Organisation; eine Sitzung gilt nur dort. */
    public function test_access_is_bound_to_its_organization(): void
    {
        $access = self::issue();
        $session = self::open($access);

        $this->assertNull(GuestAccess::code(self::OTHER, $access['id'], GuestAccess::SMS));
        $this->assertFalse(GuestAccess::revoke(self::OTHER, $access['id']));
        $this->assertFalse(GuestAccess::lock(self::OTHER, $access['id']));
        $this->assertFalse(GuestAccess::forget(self::OTHER, $access['id']));
        $this->assertNull(GuestAccess::session($session->id, self::OTHER));
        $this->assertNotNull(GuestAccess::session($session->id, self::ORG));
        $this->assertNotNull(GuestAccess::session($session->id));
    }

    /** F145 d (Entscheid 01.01.2027): Ohne begonnene Anmeldung sperrt niemand den Zugang; jeder Versuch steht im Protokoll. */
    public function test_attempts_outside_a_started_sign_in_never_lock(): void
    {
        config(['eduksx.guest_access.lock_after' => 2]);
        $access = self::issue(codeOnDemand: true);
        GuestAccess::redeem($access['token'], 'ABCDEFGH');
        $step = GuestAccess::requestCode($access['token'], GuestAccess::MAIL);
        $this->assertNotNull($step);
        foreach ([null, 'x', GuestAccess::CHALLENGE_PREFIX.'falsch'] as $challenge) {
            $this->assertNull(GuestAccess::redeem($access['token'], 'ABCDEFGH', $challenge));
        }
        $this->assertNull(DB::table('guest_accesses')->value('locked_at'));
        $this->assertSame(4, DB::table('security_events')->where('action', 'guest_access.failed')->count());
        $this->assertNull(GuestAccess::redeem($access['token'], 'ABCDEFGH', $step['challenge']));
        $this->assertNotNull(GuestAccess::redeem($access['token'], self::draw($step), $step['challenge']));

        self::later(61);
        $step = GuestAccess::requestCode($access['token'], GuestAccess::MAIL);
        $this->assertNotNull($step);
        foreach ([1, 2] as $n) {
            GuestAccess::redeem($access['token'], 'ABCDEFGH', $step['challenge']);
        }
        $this->assertNotNull(DB::table('guest_accesses')->value('locked_at'), 'aus der begonnenen Anmeldung sperren zu viele Versuche');
    }

    /** F145 a: Ein neuer Link ersetzt den alten; der Zugangscode aus dem Brief gilt weiter, Sitzungen und offene Codes enden. */
    public function test_link_can_be_replaced_while_the_letter_stays_valid(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $session = self::letterSession($access, $letter);
        $this->assertNotNull($session);
        self::later(61);
        $step = GuestAccess::verifyAccessCode($access['token'], $letter, GuestAccess::MAIL);
        $this->assertNotNull($step);

        $this->assertNull(GuestAccess::replaceLink(self::OTHER, $access['id'], GuestAccess::MAIL));
        $token = GuestAccess::replaceLink(self::ORG, $access['id'], GuestAccess::MAIL);
        $this->assertIsString($token);
        $this->assertNull(GuestAccess::session($session->id));
        $this->assertNull(GuestAccess::draw($step['code_id']));
        $this->assertNull(self::letterSession($access, $letter), 'der alte Link gilt nicht mehr');
        $this->assertNotNull(self::letterSession(['id' => $access['id'], 'token' => $token], $letter));
        $this->assertStringNotContainsString($token, (string) json_encode([DB::table('security_events')->get(), DB::table('guest_accesses')->get()]));

        GuestAccess::lock(self::ORG, $access['id']);
        $this->assertIsString(GuestAccess::replaceLink(self::ORG, $access['id'], GuestAccess::SMS));
        $this->assertNotNull(DB::table('guest_accesses')->value('locked_at'), 'die Sperre bleibt');
        try {
            GuestAccess::replaceLink(self::ORG, $access['id'], GuestAccess::LETTER);
            $this->fail('Link und Zugangscode über denselben Kanal.');
        } catch (InvalidArgumentException) {
        }
        GuestAccess::revoke(self::ORG, $access['id']);
        $this->assertNull(GuestAccess::replaceLink(self::ORG, $access['id'], GuestAccess::MAIL));
    }

    /** RO21 c, E103 g: Auf Wunsch ohne Brief: Der Zugangscode verfällt, danach gilt der Code auf Anforderung. */
    public function test_parents_can_switch_to_access_without_letter(): void
    {
        $access = self::issue();
        $this->assertFalse(GuestAccess::endAccessCode(self::ORG, $access['id']), 'ohne Zugangscode nichts umzustellen');
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $this->assertNull(GuestAccess::requestCode($access['token'], GuestAccess::MAIL));

        $this->assertTrue(GuestAccess::endAccessCode(self::ORG, $access['id']));
        $this->assertNull(self::letterSession($access, $letter));
        $step = GuestAccess::requestCode($access['token'], GuestAccess::MAIL);
        $this->assertNotNull($step);
        $this->assertNotNull(GuestAccess::redeem($access['token'], self::draw($step), $step['challenge']));
    }

    /** F145 b: Zwei Zwecke haben verschiedene Fristen; keiner geht über die Obergrenze. */
    public function test_settings_per_purpose(): void
    {
        config(['eduksx.guest_access.purposes' => [
            'transition.parent' => ['max_days' => 10, 'session_idle' => 300, 'retention_days' => 1],
            'transition.teacher' => ['max_days' => 400, 'session_idle' => 99999],
        ]]);
        $teacher = self::issue(90);
        $parent = GuestAccess::issue(self::ORG, 'transition.parent', 'transition.teacher', ['pupil' => 'p-1'], CarbonImmutable::now('UTC')->addDays(10), 'uebertritt-2027', GuestAccess::MAIL);
        foreach ([['transition.parent', 11], ['transition.teacher', 91]] as [$purpose, $days]) {
            try {
                GuestAccess::issue(self::ORG, $purpose, 'transition.teacher', self::SCOPES, CarbonImmutable::now('UTC')->addDays($days), 'uebertritt-2027', GuestAccess::MAIL);
                $this->fail($purpose.' über der Frist.');
            } catch (InvalidArgumentException) {
            }
        }
        $sessions = [self::open($teacher), self::open($parent)];
        self::later(301);
        $this->assertNotNull(GuestAccess::session($sessions[0]->id));
        $this->assertNull(GuestAccess::session($sessions[1]->id));
        self::later(1801);
        $this->assertNull(GuestAccess::session($sessions[0]->id), 'nie länger als die Obergrenze');

        self::later(12 * 86400);
        $this->assertSame(1, GuestAccess::purge());
        $this->assertSame([$teacher['id']], DB::table('guest_accesses')->pluck('id')->all());
    }

    /** F145 c: Vor dem Senden gibt es keinen Code; ein wiederholter Versand ersetzt ihn, nach dem Einlösen entsteht keiner mehr. */
    public function test_code_is_drawn_when_sending(): void
    {
        $access = self::issue(codeOnDemand: true);
        $step = GuestAccess::requestCode($access['token'], GuestAccess::MAIL);
        $this->assertNotNull($step);
        $this->assertSame(['id', 'organization_id', 'code_id', 'challenge'], array_keys($step));
        $first = self::draw($step);
        $second = self::draw($step);
        $this->assertNull(GuestAccess::redeem($access['token'], $first, $step['challenge']));
        $this->assertNotNull(GuestAccess::redeem($access['token'], $second, $step['challenge']));
        $this->assertNull(GuestAccess::draw($step['code_id']));
        $this->assertNull(GuestAccess::draw('keine-uuid'));

        self::later(61);
        $late = GuestAccess::requestCode($access['token'], GuestAccess::MAIL);
        $this->assertNotNull($late);
        self::later(601);
        $this->assertNull(GuestAccess::draw($late['code_id']), 'zu spät versandt: kein Code');
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        $this->assertSame(8, strlen($code));
        $this->assertNull(GuestAccess::draw((string) DB::table('guest_access_codes')->orderByDesc('created_at')->value('id')), 'Codes der Verwaltung ersetzt niemand');
    }

    /** F145 f: Das Prüfzeichen erkennt jedes falsche Zeichen; ein Tippfehler zählt nie als Fehlversuch. */
    public function test_typo_in_the_access_code_is_recognized(): void
    {
        $access = self::issue();
        $letter = (string) GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        $this->assertFalse(GuestAccess::typo($letter));
        $this->assertFalse(GuestAccess::typo(strtolower(substr($letter, 0, 5)).' - '.substr($letter, 5)));
        $this->assertFalse(GuestAccess::typo(self::WRONG));
        foreach (str_split($letter) as $position => $right) {
            foreach (str_split(GuestAccess::CODE_ALPHABET) as $wrong) {
                $this->assertSame($wrong !== $right, GuestAccess::typo(substr_replace($letter, $wrong, $position, 1)));
            }
        }
        $typo = substr_replace($letter, $letter[0] === '7' ? '8' : '7', 0, 1);
        foreach ([$typo, substr($letter, 1), $letter.'0', '', 'ÄÖ'] as $wrong) {
            $this->assertTrue(GuestAccess::typo($wrong));
            $this->assertNull(GuestAccess::verifyAccessCode($access['token'], $wrong, GuestAccess::MAIL));
            $this->assertNull(GuestAccess::redeemHandover($access['token'], $wrong, 'ABCDEFGH'));
        }
        $this->assertSame(0, (int) DB::table('guest_accesses')->value('failed_attempts'));
        $this->assertNotNull(GuestAccess::verifyAccessCode($access['token'], $letter, GuestAccess::MAIL));
    }

    /** F145 g: Das Protokoll nennt, wer ausgestellt, gesperrt, entsperrt, widerrufen oder gelöscht hat. */
    public function test_log_names_the_acting_person(): void
    {
        $by = new Actor('user', '0193a1b2-0000-7000-8000-0000000000b1');
        $access = GuestAccess::issue(self::ORG, 'transition.teacher', 'transition.teacher', self::SCOPES, CarbonImmutable::now('UTC')->addDays(5), 'uebertritt-2027', GuestAccess::MAIL, actor: $by);
        GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS, $by);
        GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER, $by);
        self::later(61);
        GuestAccess::handoverCode(self::ORG, $access['id'], GuestAccess::PHONE, $by);
        GuestAccess::endAccessCode(self::ORG, $access['id'], $by);
        GuestAccess::replaceLink(self::ORG, $access['id'], GuestAccess::SMS, $by);
        GuestAccess::lock(self::ORG, $access['id'], $by);
        GuestAccess::unlock(self::ORG, $access['id'], $by);
        GuestAccess::revokePurpose(self::ORG, 'transition.teacher', $by);
        GuestAccess::forget(self::ORG, $access['id'], $by);

        $events = DB::table('security_events')->orderBy('id')->get();
        $this->assertCount(10, $events);
        foreach ($events as $event) {
            $this->assertSame(['user', $by->id], [$event->actor_type, $event->actor_id], $event->action);
        }
    }

    /** R13: Der Widerruf macht offene Codes ungültig und entfernt Funktionsrolle, Geltungsbereiche und Grundlage. */
    public function test_revoke_invalidates_codes_and_clears_the_binding(): void
    {
        $access = self::issue();
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        GuestAccess::revoke(self::ORG, $access['id']);

        $this->assertNull(GuestAccess::redeem($access['token'], $code));
        $row = DB::table('guest_accesses')->first();
        $this->assertNull($row->function_role);
        $this->assertNull($row->scopes);
        $this->assertNull($row->basis);
        $this->assertSame(0, (int) $row->failed_attempts, 'ein widerrufener Link zählt nicht');
    }

    /** E40: Abgelaufene Zugänge verlieren ihre Bindung sofort, widerrufene werden nach der Frist gelöscht; die Löschung wird gezählt. */
    public function test_purge_clears_expired_and_removes_revoked_accesses(): void
    {
        $expired = self::issue(1);
        $revoked = self::issue(60);
        GuestAccess::revoke(self::ORG, $revoked['id']);
        self::later(2 * 86400);

        $this->assertSame(0, GuestAccess::purge());
        $this->assertNull(DB::table('guest_accesses')->where('id', $expired['id'])->value('scopes'));
        self::later(31 * 86400);
        $this->assertSame(2, GuestAccess::purge());
        $this->assertSame(0, DB::table('guest_accesses')->count());
        $this->assertSame('{"count":2}', DB::table('security_events')->where('action', 'guest_access.purged')->value('details'));
    }

    /** E57: Löschung auf Verlangen und bei gelöschter Organisation entfernt Zugang, Codes und Sitzungen sofort. */
    public function test_forget_deletes_immediately(): void
    {
        $one = self::issue();
        self::open($one);
        $two = self::issue();
        self::issue(organization: self::OTHER);

        $this->assertTrue(GuestAccess::forget(self::ORG, $one['id']));
        $this->assertSame(0, DB::table('guest_access_sessions')->count());
        $this->assertSame(0, DB::table('guest_access_codes')->count());
        $this->assertSame(1, GuestAccess::forgetOrganization(self::ORG));
        $this->assertSame(0, DB::table('guest_accesses')->where('id', $two['id'])->count());
        $this->assertSame(1, DB::table('guest_accesses')->count());
        $this->assertSame(0, GuestAccess::forgetOrganization('keine-uuid'));
    }

    /** E44, E68: Ohne Sicherheitsprotokoll stellt der Baustein nichts aus und lässt niemanden ein. */
    public function test_without_security_log_nothing_works(): void
    {
        $access = self::issue();
        $code = (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        Schema::drop('security_events');

        $this->assertNull(GuestAccess::redeem($access['token'], $code));
        $this->expectException(LogicException::class);
        self::issue();
    }

    /** E44: Einstellungen lassen sich nur strenger wählen; Werte über der Obergrenze gelten nicht. */
    public function test_settings_cannot_be_loosened(): void
    {
        config(['eduksx.guest_access.session_max' => 999999, 'eduksx.guest_access.session_idle' => 999999, 'eduksx.guest_access.lock_after' => 999]);
        $access = self::issue();
        $session = self::open($access);

        $this->assertSame('2026-12-18 12:00:00', $session->expiresAt->format('Y-m-d H:i:s'));
        self::later(1801);
        $this->assertNull(GuestAccess::session($session->id));
        GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER);
        foreach (range(1, 15) as $n) {
            GuestAccess::verifyAccessCode($access['token'], self::WRONG, GuestAccess::SMS);
        }
        $this->assertNotNull(DB::table('guest_accesses')->value('locked_at'));
    }

    /** R34: Ohne Schalter stellt der Baustein nichts aus und lässt nichts ein. */
    public function test_disabled_gives_nothing(): void
    {
        $access = self::issue();
        $session = self::open($access);
        config(['eduksx.guest_access.enabled' => false]);

        $this->assertNull(GuestAccess::session($session->id));
        $this->assertNull(GuestAccess::redeem($access['token'], 'ABCDEFGH'));
        $this->assertSame(0, GuestAccess::purge());
        $this->expectException(LogicException::class);
        self::issue();
    }

    /** R34: Ohne ausreichend langen Schlüssel werden keine Codes ausgestellt. */
    public function test_missing_key_refuses(): void
    {
        $access = self::issue();
        config(['eduksx.guest_access.hash_key' => null, 'app.key' => 'kurz']);

        $this->expectException(LogicException::class);
        GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
    }

    /** R13: Das Aufräumen läuft im Zeitplan, sobald der Baustein ein ist. */
    public function test_schedule_runs_only_when_enabled(): void
    {
        $names = array_map(fn ($event): ?string => $event->description, $this->app->make(Schedule::class)->events());

        $this->assertContains('eduksx-guest-access-prune', $names);
    }

    /** E80, R13: Lernende erhalten vorerst keinen Zugang ohne Konto, auch nicht mit einer eigenen Rolle der Schule im Bereich; die Meldung nennt den Grund. */
    public function test_pupils_get_no_access_without_account(): void
    {
        foreach (['pupil.student', 'pupil.class_council_member', 'org.pupil.peer_mentor'] as $role) {
            try {
                GuestAccess::issue(self::ORG, 'transition.pupil', $role, ['pupil' => 'p-1'],
                    CarbonImmutable::now('UTC')->addDays(30), 'uebertritt-2027', GuestAccess::MAIL);
                $this->fail("Zugang für {$role} ausgestellt");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('E80', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('guest_accesses')->count());
        $this->assertTrue(GuestAccess::excluded('pupil.school_parliament_member'));
        $this->assertFalse(GuestAccess::excluded('parent.guardian'));
        $this->assertFalse(GuestAccess::excluded('org.parent.helper'));
        $this->assertFalse(GuestAccess::excluded(null), 'Bestätigung ohne Funktionsrolle (E54) bleibt');
    }

    /** E80, R13: Abgebende Lehrpersonen und Eltern erhalten den Zugang unverändert. */
    public function test_teachers_and_parents_keep_access_without_account(): void
    {
        $parent = GuestAccess::issue(self::ORG, 'transition.parent', 'parent.guardian', ['pupil' => 'p-1'],
            CarbonImmutable::now('UTC')->addDays(30), 'uebertritt-2027', GuestAccess::MAIL);

        $this->assertSame('parent.guardian', self::open($parent)->functionRole);
        $this->assertSame('transition.teacher', self::open(self::issue())->functionRole);
    }

    /** E80: Ein bestehender Zugang mit einer Rolle von Lernenden läuft nicht weiter: keine Sitzung, kein Code, kein Einlösen. */
    public function test_existing_pupil_access_stops(): void
    {
        $access = self::issue();
        $session = self::open($access);
        self::later(120);
        $code = GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS);
        $this->assertIsString($code);
        // so stünde ein Zugang da, der vor E80 ausgestellt wurde
        DB::table('guest_accesses')->where('id', $access['id'])->update(['function_role' => 'pupil.student', 'scopes' => json_encode(['pupil' => 'p-1'])]);

        $this->assertNull(GuestAccess::session($session->id));
        $this->assertNull(GuestAccess::redeem($access['token'], (string) $code));
        $this->assertNull(GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS));
        $this->assertNull(GuestAccess::accessCode(self::ORG, $access['id'], GuestAccess::LETTER));

        // der tägliche Lauf widerruft den Zugang und entfernt Rolle, Kind und Grundlage sofort (Datenminimierung)
        $other = self::issue();
        GuestAccess::purge();
        $row = DB::table('guest_accesses')->where('id', $access['id'])->sole();
        $this->assertNotNull($row->revoked_at);
        $this->assertSame([null, null, null], [$row->function_role, $row->scopes, $row->basis]);
        $this->assertSame('transition.teacher', DB::table('guest_accesses')->where('id', $other['id'])->value('function_role'));
        $this->assertSame(1, DB::table('security_events')->where('action', 'guest_access.excluded_revoked')->count());
    }

    /** F145 b: Auch der Abstand zwischen zwei Codes lässt sich nur strenger einstellen; darunter gelten 30 Sekunden. */
    public function test_interval_between_codes_has_a_lower_bound(): void
    {
        config(['eduksx.guest_access.code_interval' => 1, 'eduksx.guest_access.purposes' => ['a.b' => ['code_interval' => 5], 'a.c' => ['code_interval' => 120]]]);
        $this->assertSame([30, 30, 120], array_map(fn (string $purpose): int => GuestAccess::setting($purpose, 'code_interval', 60), ['x', 'a.b', 'a.c']));
    }
}
