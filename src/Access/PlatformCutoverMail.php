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
 * Meldung zum Anschluss an Ident an die Funktionsadresse (Architektur KONZEPT-ROLLEN §8p PE4, PE8; #563): nur Anzahl, Datum und
 * Instanz, keine Konten und keine Rollen.
 *
 * @internal
 */
final class PlatformCutoverMail extends Mailable implements ShouldQueue
{
    use Queueable;

    /** Der Stichtag naht. */
    public const DUE = 'due';

    /** Rollen ruhen. */
    public const RESTED = 'rested';

    private const TIMEZONE = 'Europe/Zurich';

    public function __construct(public readonly string $kind, public readonly int $count, public readonly string $at) {}

    /** Zustellung nach allen Versuchen gescheitert; ohne Fehlertext, er kann die Adresse nennen. */
    public function failed(Throwable $e): void
    {
        Log::error('eduksx.platform_cutover.notice_failed', ['kind' => $this->kind, 'exception' => $e::class]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Anschluss an EduKSX-Ident – '.self::instance());
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.platform-cutover';

        return new Content(text: $view, with: ['kind' => $this->kind, 'number' => $this->count, 'instance' => self::instance(),
            'time' => CarbonImmutable::parse($this->at)->setTimezone(self::TIMEZONE)->format('d.m.Y, H:i').' Uhr']);
    }

    private static function instance(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? $host : (string) config('app.name');
    }
}
