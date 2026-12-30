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
 * Namen und Konto an die Funktionsadresse. Sperren und Entsperren (#554, ZF9): `locked`, `unlocked` an die Person ohne
 * den Grund, `…_notice` an die Funktionsadresse. Läuft verschlüsselt über die Warteschlange.
 *
 * @internal
 */
final class AccountManagementMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const KINDS = ['reset' => 'Zweiter Faktor zurückgesetzt', 'notice' => 'Zweiter Faktor eines Kontos zurückgesetzt',
        'locked' => 'Konto gesperrt', 'unlocked' => 'Konto wieder offen', 'locked_notice' => 'Ein geschütztes Konto wurde gesperrt', 'unlocked_notice' => 'Ein geschütztes Konto wurde entsperrt'];

    public function __construct(public readonly string $kind, #[\SensitiveParameter] public readonly ?string $url = null, public readonly bool $code = false, public readonly ?string $case = null,
        public readonly ?string $account = null, public readonly ?string $organization = null)
    {
        if (! isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException("Unbekannte Art «{$kind}».");
        }
    }

    /** Zustellung nach allen Versuchen gescheitert. */
    public function failed(Throwable $e): void
    {
        AccountManagement::mailFailed($this->case, $this->kind, $this->account, $this->organization);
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
