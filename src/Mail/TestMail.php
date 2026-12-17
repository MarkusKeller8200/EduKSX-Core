<?php

namespace EduKSX\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Testmail je Verbindung (#89, aus dem Glossary #40): prüft die Einstellung, sofort und ohne Warteschlange.
 * Text mit `php artisan vendor:publish --tag=eduksx-views` anpassbar (`mail/test.blade.php`).
 *
 * @experimental
 */
final class TestMail extends Mailable
{
    public function __construct(public readonly string $connectionName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Testmail – '.config('app.name'));
    }

    public function content(): Content
    {
        /** @var view-string $view Paketansicht (eduksx::), Larastan kennt nur Ansichten der Anwendung */
        $view = 'eduksx::mail.test';

        return new Content(markdown: $view, with: ['connectionName' => $this->connectionName]);
    }
}
