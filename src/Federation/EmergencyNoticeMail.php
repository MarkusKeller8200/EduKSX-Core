<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;
use Throwable;

/**
 * Meldung zu einem Notfallkonto an die Funktionsadressen (KONZEPT-ANMELDUNG NK5, #352): nur Ereignis, Zeitpunkt, Instanz und
 * Nummer; ohne Link, Namen und Adresse des Geräts. Der Text ist fest (`mail/emergency-notice.blade.php`).
 *
 * @internal
 */
final class EmergencyNoticeMail extends Mailable implements ShouldQueue
{
    use Queueable;

    private const TIMEZONE = 'Europe/Zurich';

    public function __construct(public readonly string $event, public readonly int $number, public readonly string $at)
    {
        if (! in_array($event, EmergencyAccess::EVENTS, true)) {
            throw new InvalidArgumentException('Unbekanntes Ereignis eines Notfallkontos.');
        }
    }

    /** Zustellung nach allen Versuchen gescheitert. */
    public function failed(Throwable $e): void
    {
        EmergencyAccess::noticeFailed($this->number, $this->event);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: EmergencyAccess::label($this->number).' – '.self::instance());
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.emergency-notice';

        return new Content(text: $view, with: ['event' => $this->event, 'account' => EmergencyAccess::label($this->number), 'instance' => self::instance(),
            'time' => CarbonImmutable::parse($this->at)->setTimezone(self::TIMEZONE)->format('d.m.Y, H:i').' Uhr']);
    }

    private static function instance(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? $host : (string) config('app.name');
    }
}
