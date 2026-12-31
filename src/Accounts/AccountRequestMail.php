<?php

namespace EduKSX\Core\Accounts;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use InvalidArgumentException;

/**
 * Mails zu Einladung und Registrierung (#354, RG7): ohne Freitext und ohne Namen, mit dem Hinweis «nicht angefordert?
 * ignorieren», keine Erinnerungen. Läuft verschlüsselt über die Warteschlange (Adresse und Link im Auftrag). Text mit
 * `php artisan vendor:publish --tag=eduksx-views` anpassbar (`mail/account-request.blade.php`).
 *
 * @internal
 */
final class AccountRequestMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Art → Betreff. */
    public const KINDS = [
        'invitation' => 'Einladung',
        'confirm' => 'Adresse bestätigen',
        'activation' => 'Konto aktivieren',
        'rejected' => 'Ihre Registrierung',
    ];

    public function __construct(public readonly string $kind, #[\SensitiveParameter] public readonly ?string $url = null, public readonly ?int $validHours = null)
    {
        if (! isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException("Unbekannte Art «{$kind}».");
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::KINDS[$this->kind].' – '.config('app.name'));
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.account-request';

        return new Content(markdown: $view, with: ['kind' => $this->kind, 'url' => $this->url, 'validHours' => $this->validHours, 'passkey' => PasskeyRequirement::enabledAt() !== null]);
    }
}
