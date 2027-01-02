<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Security\SecurityLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Nachricht an die bisherige Adresse, wenn eine neue aus Ident an ihre Stelle tritt (KONZEPT-ANMELDUNG FA9, #686): ohne die neue
 * Adresse und ohne Namen, mit dem Weg zum Einspruch. Läuft verschlüsselt über die Warteschlange.
 *
 * @internal
 */
final class ProfileMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $objection, public readonly string $accountId) {}

    public static function notify(#[\SensitiveParameter] string $address, string $objection, string $accountId): void
    {
        try {
            Mail::to($address)->queue((new self($objection, $accountId))->afterCommit());
        } catch (Throwable $e) {
            self::missed($accountId, $e);
        }
    }

    public function failed(Throwable $e): void
    {
        self::missed($this->accountId, $e);
    }

    private static function missed(string $accountId, Throwable $e): void
    {
        Log::warning('eduksx.federation.profile_mail_failed', ['exception' => $e::class]);   // nie der Text: er kann die Adresse nennen
        if (SecurityLog::installed()) {
            SecurityLog::step('profile.mail_failed', ['type' => 'account', 'id' => $accountId], 'failed', Federation::fixedOrganization());
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('eduksx::auth.federation_profile_mail_subject').' – '.config('app.name'));
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.profile-address';

        return new Content(markdown: $view, with: ['objection' => $this->objection]);
    }
}
