<?php

namespace EduKSX\Core\Auth;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;

/**
 * Mail von {@see SignInNotices} an die Person: fester Text mit Zeitpunkt und Modul, ohne Link (#385).
 *
 * @internal
 */
final class SignInNoticeMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const TIMEZONE = 'Europe/Zurich';

    private const SUBJECTS = ['unfamiliar' => 'Anmeldung aus einer neuen Umgebung', 'locked' => 'Anmeldung mit Passwort vorübergehend gesperrt'];

    public function __construct(public readonly string $kind, public readonly string $at, public readonly int $minutes = 0)
    {
        if (! isset(self::SUBJECTS[$kind])) {
            throw new InvalidArgumentException('Unbekannte Art einer Mail zur Anmeldung.');
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::SUBJECTS[$this->kind].' – '.config('app.name'));
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.sign-in-notice';

        return new Content(text: $view, with: ['kind' => $this->kind, 'minutes' => $this->minutes, 'module' => (string) config('app.name'),
            'time' => CarbonImmutable::parse($this->at)->setTimezone(self::TIMEZONE)->format('d.m.Y, H:i').' Uhr']);
    }
}
