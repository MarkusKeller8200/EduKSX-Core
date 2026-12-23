<?php

namespace EduKSX\Core\Accounts;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;
use Throwable;

/**
 * Mails zum Zurücksetzen des zweiten Faktors (#95, ZF4, ZF7): `reset` mit Link an die betroffene Person, `notice` ohne
 * Namen und Konto an die Funktionsadresse. Läuft verschlüsselt über die Warteschlange.
 *
 * @internal
 */
final class AccountManagementMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const KINDS = ['reset' => 'Zweiter Faktor zurückgesetzt', 'notice' => 'Zweiter Faktor eines Kontos zurückgesetzt'];

    public function __construct(public readonly string $kind, #[\SensitiveParameter] public readonly ?string $url = null, public readonly bool $code = false, public readonly ?string $case = null)
    {
        if (! isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException("Unbekannte Art «{$kind}».");
        }
    }

    /** Zustellung nach allen Versuchen gescheitert. */
    public function failed(Throwable $e): void
    {
        AccountManagement::mailFailed($this->case, $this->kind);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::KINDS[$this->kind].' – '.config('app.name'));
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.account-management';

        return new Content(markdown: $view, with: ['kind' => $this->kind, 'url' => $this->url, 'code' => $this->code, 'case' => $this->case, 'minutes' => AccountManagement::LINK_MINUTES]);
    }
}
