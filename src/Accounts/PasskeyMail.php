<?php

namespace EduKSX\Core\Accounts;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Throwable;

/**
 * Mails zur Passkey-Pflicht (#424, KONZEPT-ANMELDUNG §3d PP3, PP7, PP10): Links und Meldungen an die Person, `exception_notice`
 * ohne Namen und Konto an die Funktionsadresse. Läuft verschlüsselt über die Warteschlange.
 *
 * @internal
 */
final class PasskeyMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const KINDS = [
        'setup' => 'Passkey einrichten',
        'recovery' => 'Neuen Passkey einrichten',
        'added' => 'Passkey eingerichtet',
        'exception' => 'Befristete Ausnahme von der Passkey-Pflicht',
        'exception_notice' => 'Ausnahme von der Passkey-Pflicht erteilt',
        'student_report' => 'Passkeys der Lernenden: Zusammenfassung',
        'student_password_report' => 'Passwörter der Lernenden: Zusammenfassung',
    ];

    /** @param  array{until: string, first: int, reset: int, teachers: int, most: int, cases: list<string>}|null  $summary  nur für `student_report` und `student_password_report` */
    public function __construct(public readonly string $kind, #[\SensitiveParameter] public readonly ?string $url = null, public readonly ?string $until = null, public readonly ?string $case = null, public readonly ?array $summary = null)
    {
        if (! isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException("Unbekannte Art «{$kind}».");
        }
    }

    /** Einreihen nach dem Abschluss der Transaktion; ein Fehler steht im Protokoll und hält den Schritt nicht auf. */
    public static function dispatchTo(string $address, self $mail): void
    {
        try {
            Mail::to($address)->queue($mail->afterCommit());
        } catch (Throwable $e) {
            Log::warning('eduksx.passkeys.mail_failed', ['kind' => $mail->kind, 'exception' => $e::class]);   // nie der Text: er kann die Adresse nennen
            PasskeyRequirement::log('passkey.mail_failed', null, null, null, ['kind' => $mail->kind], 'failed');
        }
    }

    /** Funktionsadresse für die Kontrolle, dieselbe wie beim Zurücksetzen (ZF7). */
    public static function contact(): ?string
    {
        $contact = config('eduksx.account_management.contact');

        return is_string($contact) && filter_var($contact, FILTER_VALIDATE_EMAIL) !== false ? $contact : null;
    }

    /** Zustellung nach allen Versuchen gescheitert. */
    public function failed(Throwable $e): void
    {
        PasskeyRequirement::log('passkey.mail_failed', null, null, null, ['kind' => $this->kind], 'failed');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::KINDS[$this->kind].' – '.config('app.name'));
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.passkey';

        return new Content(markdown: $view, with: ['kind' => $this->kind, 'url' => $this->url, 'until' => $this->until, 'case' => $this->case, 'summary' => $this->summary, 'minutes' => PasskeySetup::LINK_MINUTES]);
    }
}
