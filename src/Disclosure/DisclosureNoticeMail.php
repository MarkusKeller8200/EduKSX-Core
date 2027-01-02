<?php

namespace EduKSX\Core\Disclosure;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meldung jeder Auskunft an die Funktionsadresse (KONZEPT-ADMINSEITEN E4-3, #681): nur Vorgang, Zeitpunkt und Instanz, ohne Konto, Name,
 * Geschäftsnummer und ohne Angabe, ob schützenswerte Daten dabei sind.
 *
 * @internal
 */
final class DisclosureNoticeMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $request, public readonly string $at) {}

    /** Zustellung nach allen Versuchen gescheitert; ohne Fehlertext, er kann die Adresse nennen. */
    public function failed(Throwable $e): void
    {
        Log::error('eduksx.disclosure.notice_failed', ['request' => $this->request, 'exception' => $e::class]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Auskunft erstellt – '.self::instance());
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.disclosure-notice';

        return new Content(text: $view, with: ['request' => $this->request, 'instance' => self::instance(),
            'time' => CarbonImmutable::parse($this->at)->setTimezone('Europe/Zurich')->format('d.m.Y, H:i').' Uhr']);
    }

    private static function instance(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? $host : (string) config('app.name');
    }
}
