<?php

namespace EduKSX\Core\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Server oder Port einer SMTP-Verbindung ist nicht erlaubt oder nicht auffindbar ({@see SmtpHost}). Die Meldung nennt weder Name noch Adresse.
 *
 * @internal
 */
final class SmtpHostRefused extends TransportException {}
