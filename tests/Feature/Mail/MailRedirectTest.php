<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailRedirect;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;

/** Mails auf dev und test umleiten (#648). Alle Adressen sind erfunden. */
final class MailRedirectTest extends TestCase
{
    use RefreshDatabase;

    private const TO = 'test@betrieb.ch';

    /** @var list<SentMessage> */
    private static array $sent = [];

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail-connections');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.mail_redirect', (require __DIR__.'/../../../config/eduksx.php')['mail_redirect']);   // wie ab Werk
        $app['config']->set('mail.mailers.probe', ['transport' => 'probe']);
        $app['config']->set('mail.default', 'probe');
        $app['config']->set('mail.from', ['address' => 'modul@schule.ch', 'name' => 'Modul']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$sent = [];
        Mail::extend('probe', fn () => new class(self::$sent) extends AbstractTransport
        {
            /** @param  list<SentMessage>  $sent */
            public function __construct(private array &$sent)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $this->sent[] = $message;
            }

            public function __toString(): string
            {
                return 'probe';
            }
        });
    }

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     */
    private function send(array $to, array $cc = [], array $bcc = []): void
    {
        Mail::raw('Text', fn (Message $m) => $m->to($to)->cc($cc)->bcc($bcc)->subject('Betreff'));
    }

    /** @return list<string> wohin die letzte Mail wirklich ging */
    private function recipients(): array
    {
        $last = end(self::$sent);

        return $last === false ? [] : array_map(fn (Address $a): string => $a->getAddress(), $last->getEnvelope()->getRecipients());
    }

    public function test_ab_werk_geht_ohne_umleitungsadresse_nichts_an_fremde(): void
    {
        $this->send(['mutter@familie.ch'], ['vater@familie.ch'], ['schule@gemeinde.ch']);
        $this->assertSame([], self::$sent);

        $this->send(['anna@schule.example', 'mutter@familie.ch'], ['vater@familie.ch']);
        $this->assertSame(['anna@schule.example'], $this->recipients());
        $this->assertNull(self::$sent[0]->getOriginalMessage()->getHeaders()->get(MailRedirect::HEADER), 'nichts umgeleitet');
        $this->assertStringNotContainsString('familie.ch', self::$sent[0]->toString());

        $this->send(['mutter@familie.ch'], [], ['anna@schule.example']);
        $this->assertSame(['anna@schule.example'], $this->recipients(), 'nur noch in Bcc');
    }

    public function test_umleitung_auch_in_cc_und_bcc(): void
    {
        config(['eduksx.mail_redirect.to' => self::TO]);
        $this->send(['mutter@familie.ch', 'anna@schule.example'], ['vater@familie.ch'], ['leitung@gemeinde.ch']);

        $this->assertEqualsCanonicalizing(['anna@schule.example', self::TO, self::TO, self::TO], $this->recipients(), 'je Kopfzeile ein Eintrag');
        $message = self::$sent[0]->getOriginalMessage();
        $this->assertSame(['anna@schule.example', self::TO], array_map(fn (Address $a): string => $a->getAddress(), $message->getTo()));
        $this->assertSame('Umgeleitet: m***@familie.ch', $message->getTo()[1]->getName());
        $this->assertSame('Umgeleitet: v***@familie.ch', $message->getCc()[0]->getName());
        $this->assertSame('yes', $message->getHeaders()->get(MailRedirect::HEADER)?->getBodyAsString());
        foreach (['mutter@', 'vater@', 'leitung@', 'gemeinde.ch'] as $hidden) {
            $this->assertStringNotContainsString($hidden, self::$sent[0]->toString());
        }
    }

    public function test_viele_empfaenger_werden_ein_eintrag(): void
    {
        config(['eduksx.mail_redirect.to' => self::TO]);
        $this->send(['a@familie.ch', 'b@familie.ch', 'c@familie.ch', 'd@familie.ch', 'e@familie.ch']);

        $this->assertSame([self::TO], $this->recipients());
        $this->assertSame('Umgeleitet: a***@familie.ch, b***@familie.ch, c***@familie.ch und 2 weitere', self::$sent[0]->getOriginalMessage()->getTo()[0]->getName());

        $this->send(['a@familie.ch', 'b@familie.ch', 'c@familie.ch']);
        $this->assertStringEndsWith('c***@familie.ch', self::$sent[1]->getOriginalMessage()->getTo()[0]->getName());
    }

    public function test_erlaubte_adressen_gehen_unveraendert(): void
    {
        $this->send(['anna@schule.example']);
        $this->assertSame(['anna@schule.example'], $this->recipients());

        config(['eduksx.mail_redirect.to' => self::TO]);
        $this->send([strtoupper(self::TO)]);
        $this->assertSame('', self::$sent[1]->getOriginalMessage()->getTo()[0]->getName(), 'die Umleitungsadresse selbst');
    }

    /** @return array<string, array{string, string, bool}> */
    public static function addresses(): array
    {
        return [
            'Vorgabe' => ['.example', 'a@schule.example', true],
            'Vorgabe, nur als Teil davor' => ['.example', 'a@schule.example.ch', false],
            'Vorgabe, ohne Punkt' => ['.example', 'a@myexample', false],
            'genau die Domain' => ['schule.ch, .example', 'A@Schule.CH', true],
            'keine Domain darunter' => ['schule.ch', 'a@sub.schule.ch', false],
            'keine ähnliche Domain' => ['schule.ch', 'a@andereschule.ch', false],
            'Domain im Namen' => ['schule.ch', '"x@schule.ch"@familie.ch', false],
            'eine Adresse' => ['tester@schule.ch', 'tester@schule.ch', true],
            'andere Adresse' => ['tester@schule.ch', 'x.tester@schule.ch', false],
            'nur ein Punkt' => ['.', 'a@familie.ch', false],
            'leer' => ['', 'a@schule.example', false],
            'ohne Domain' => ['.example', 'schule.example', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_erlaubte_domains(string $domains, string $address, bool $allowed): void
    {
        config(['eduksx.mail_redirect.allowed_domains' => $domains]);
        $this->assertSame($allowed, MailRedirect::allowed($address));
    }

    public function test_in_der_produktion_und_ausgeschaltet_unveraendert(): void
    {
        config(['app.env' => 'production', 'eduksx.mail_redirect.to' => self::TO]);
        $this->send(['mutter@familie.ch']);
        $this->assertSame(['mutter@familie.ch'], $this->recipients());
        $this->assertFalse(MailRedirect::drops('mutter@familie.ch'));

        config(['app.env' => 'testing', 'eduksx.mail_redirect.enabled' => false]);
        $this->send(['vater@familie.ch']);
        $this->assertSame(['vater@familie.ch'], $this->recipients());

        config(['eduksx.mail_redirect.enabled' => null]);
        $this->assertTrue(MailRedirect::active(), 'unklare Angabe');
    }

    public function test_empfaenger_des_moduls_kann_sie_nicht_umgehen(): void
    {
        Event::listen(MessageSending::class, fn (): bool => true);
        $this->send(['mutter@familie.ch']);
        $this->assertSame([], self::$sent);

        // ein eigenes Nein des Moduls gilt weiter
        $this->app['events']->forget(MessageSending::class);
        Event::listen(MessageSending::class, MailRedirect::handle(...));
        Event::listen(MessageSending::class, fn (): bool => false);
        $this->send(['anna@schule.example']);
        $this->assertSame([], self::$sent);
    }

    public function test_versandwege_ohne_versand_bleiben_unveraendert(): void
    {
        config(['mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array']]);
        $this->send(['mutter@familie.ch']);
        $this->assertSame('mutter@familie.ch', Mail::mailer('array')->getSymfonyTransport()->messages()[0]->getEnvelope()->getRecipients()[0]->getAddress());
    }

    public function test_protokoll_nennt_nur_anzahlen(): void
    {
        Log::spy();
        $this->send(['mutter@familie.ch', 'vater@familie.ch']);
        Log::shouldHaveReceived('info')->once()->with('eduksx.mail.redirected', ['redirected' => 0, 'dropped' => 2]);
    }

    /** Auch für die Testmail des Core; ohne Empfänger meldet sie nicht «gesendet». */
    public function test_testmail(): void
    {
        $connection = MailConnections::create(['name' => 'Probe', 'provider' => 'smtp', 'host' => 'mail.schule.ch', 'port' => 465,
            'encryption' => 'tls', 'from_address' => 'modul@schule.ch']);
        try {
            MailConnections::test($connection->id, 'mutter@familie.ch');
            $this->fail('müsste scheitern');
        } catch (ProblemException $e) {
            $this->assertSame([422, 'mail_test_failed'], [$e->status, $e->problemCode]);
        }
        $this->assertNull($connection->refresh()->verified_at);
        $this->assertSame(['active' => true, 'to' => null, 'allowed' => ['.example']], MailConnections::overview()['redirect']);
        $this->assertFalse(MailRedirect::drops('anna@schule.example'));
        config(['eduksx.mail_redirect.to' => self::TO]);
        $this->assertFalse(MailRedirect::drops('mutter@familie.ch'));
    }

    public function test_zustand_auf_der_systemseite(): void
    {
        $row = function (): array {
            $rows = array_values(array_filter(SystemChecks::run(), fn (SystemCheck $c): bool => $c->name === 'Umleitung auf dev und test'));
            $this->assertCount(1, $rows);

            return [$rows[0]->status, $rows[0]->hint];
        };
        [$status, $hint] = $row();
        $this->assertSame('ok', $status);
        $this->assertStringContainsString('gehen nicht hinaus', $hint);

        config(['eduksx.mail_redirect.to' => self::TO, 'eduksx.mail_redirect.allowed_domains' => ['tester@schule.ch']]);
        $this->assertSame(['ok', 'Mails an fremde Adressen gehen an t***@betrieb.ch.'], $row());
        $this->assertSame(['t***@schule.ch'], MailRedirect::state()['allowed']);

        config(['eduksx.mail_redirect.to' => 'kein Mail']);
        $this->assertNull(MailRedirect::address());
        $this->assertSame('warning', $row()[0]);

        config(['eduksx.mail_redirect.enabled' => false]);
        $this->assertStringContainsString('echte Personen', $row()[1]);

        config(['app.env' => 'production']);
        $this->assertSame(['ok', 'In der Produktion ausgeschaltet.'], $row());
    }
}
