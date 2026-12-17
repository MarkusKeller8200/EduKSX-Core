<?php

namespace EduKSX\Core\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Anbieter hat den Versand abgelehnt (z. B. fehlende Berechtigung Mail.Send bzw. gmail.send, Absender nicht erlaubt).
 *
 * @experimental
 */
final class SendRejected extends TransportException {}
