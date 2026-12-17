<?php

namespace EduKSX\Core\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Anmeldung beim Anbieter (OAuth-Token) abgelehnt: Mandant, Client-ID, Secret bzw. Schlüssel oder Delegation prüfen.
 *
 * @experimental
 */
final class AuthenticationFailed extends TransportException {}
