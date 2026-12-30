<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meldung zu einem heiklen Befehl an die Funktionsadresse (Architektur KONZEPT-ROLLEN §8o SB5; #555): nur Befehl, Ergebnis,
 * Zeitpunkt und Instanz; ohne Konto, Kürzel, Auftrag und Link.
 *
 * @internal
 */
final class CommandNoticeMail extends Mailable implements ShouldQueue
{
    use Queueable;

    private const TIMEZONE = 'Europe/Zurich';

    public function __construct(public readonly string $command, public readonly string $step, public readonly string $outcome, public readonly string $at) {}

    /** Zustellung nach allen Versuchen gescheitert; ohne Fehlertext, er kann die Adresse nennen. */
    public function failed(Throwable $e): void
    {
        Log::error('eduksx.command.notice_failed', ['command' => $this->command, 'outcome' => $this->outcome, 'exception' => $e::class]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Befehl auf dem Server – '.self::instance());
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.command-notice';

        return new Content(text: $view, with: ['command' => $this->command, 'step' => $this->step, 'outcome' => $this->outcome, 'instance' => self::instance(),
            'time' => CarbonImmutable::parse($this->at)->setTimezone(self::TIMEZONE)->format('d.m.Y, H:i').' Uhr']);
    }

    private static function instance(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? $host : (string) config('app.name');
    }
}
