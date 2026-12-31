<?php

namespace EduKSX\Core\Security;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;
use Throwable;

/**
 * Meldung von {@see Alerts} an eine Funktionsadresse: fester Text mit Muster, Modul, Zeitfenster und Schwelle, ohne Link und ohne
 * Angaben zu Person, Adresse oder Datensatz (#385).
 *
 * @internal
 */
final class AlertMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const TIMEZONE = 'Europe/Zurich';

    private const TEXTS = [
        'sign_in_failures.account' => 'Bei einem Konto sind viele Anmeldungen gescheitert.',
        'sign_in_failures.address' => 'Von derselben Internetadresse sind viele Anmeldungen gescheitert.',
        'sign_in_failures.module' => 'Im ganzen Modul sind viele Anmeldungen gescheitert.',
        'protected_records.elevated' => 'Ein Konto hat viele Datensätze mit erhöhtem Schutz geöffnet.',
        'protected_records.sensitive' => 'Ein Konto hat viele besonders schützenswerte Datensätze geöffnet.',
        'denials.same' => 'Ein Konto wurde oft mit demselben Zugriff abgewiesen.',
        'denials.records' => 'Ein Konto wurde bei vielen verschiedenen Datensätzen abgewiesen.',
        'elevated_rights.each' => 'Ein Konto hat neue erhöhte Rechte erhalten.',
    ];

    public function __construct(public readonly string $pattern, public readonly string $scope, public readonly int $minutes, public readonly int $threshold, public readonly string $at,
        public readonly ?string $organizationId = null)
    {
        if (! isset(self::TEXTS[$pattern.'.'.$scope])) {
            throw new InvalidArgumentException('Unbekanntes Muster einer Meldung.');
        }
    }

    /** Zustellung nach allen Versuchen gescheitert. */
    public function failed(Throwable $e): void
    {
        Alerts::noticeFailed($this->pattern, $this->organizationId, $e);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Auffälliges Ereignis – '.config('app.name'));
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.alert';

        return new Content(text: $view, with: ['event' => self::TEXTS[$this->pattern.'.'.$this->scope], 'module' => (string) config('app.name'),
            'window' => $this->pattern === Alerts::ELEVATED_RIGHTS ? null : $this->threshold.' in '.$this->minutes.' Minuten',
            'time' => CarbonImmutable::parse($this->at)->setTimezone(self::TIMEZONE)->format('d.m.Y, H:i').' Uhr']);
    }
}
