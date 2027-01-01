<?php

namespace EduKSX\Core\Mail\Transport;

use Closure;
use EduKSX\Core\Fetch\Addresses;

/**
 * Server einer SMTP-Verbindung prüfen, bevor Core sich verbindet (#117, SSRF): Der Name wird einmal aufgelöst, jede
 * Adresse geprüft und dann genau eine davon verwendet; so kann ein DNS-Eintrag nicht zwischen Prüfung und Verbindung
 * auf eine interne Adresse umschwenken (DNS-Rebinding).
 *
 * - Interne, lokale und reservierte Adressen (127.0.0.0/8, 10/8, 172.16/12, 192.168/16, 169.254/16, 100.64/10, ::1,
 *   fc00::/7, fe80::/10 …) nur mit `eduksx.mail.smtp_private_hosts` = true (z. B. eigener Mailserver im Schulnetz);
 *   link-lokale Adressen und Metadatendienste nie. Die Regel ist dieselbe wie beim sicheren Abruf ({@see Addresses}, #652).
 * - Ports nur aus `eduksx.mail.smtp_ports` (Vorgabe 25, 465, 587, 2525).
 * - Mit `eduksx.mail.smtp_names_only` nur vollständige Servernamen, keine IP-Adressen (#609).
 * - Beim Speichern gilt dieselbe Regel ({@see problems()}); nur ein Name, der sich noch nicht auflösen lässt, ist dort zulässig.
 * - Meldungen nennen weder Name noch Adresse (landen sonst über Ausnahmen im Log).
 *
 * @experimental
 */
final class SmtpHost
{
    /** @var (Closure(string): list<string>)|null  Auflösung für Tests */
    private static ?Closure $resolver = null;

    /** @param  (callable(string): list<string>)|null  $resolver */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver === null ? null : $resolver(...);
    }

    /**
     * Geprüfte IP-Adresse für die Verbindung.
     *
     * @throws SmtpHostRefused
     */
    public static function resolve(string $host, int $port): string
    {
        $addresses = Addresses::of($host, self::$resolver);
        foreach (self::check($host, $port, $addresses) as $problem) {
            throw new SmtpHostRefused($problem);
        }
        if ($addresses === []) {
            throw new SmtpHostRefused('Der Name des SMTP-Servers lässt sich nicht auflösen.');
        }

        return $addresses[0];
    }

    /**
     * Was an Server und Port nicht erlaubt ist, als Meldung je Feld (#609); leer: in Ordnung. Ein Name, der sich noch nicht auflösen lässt,
     * gilt hier als zulässig: Geprüft wird er beim Verbinden nochmals.
     *
     * @return array{host?: string, port?: string}
     */
    public static function problems(string $host, int $port): array
    {
        return self::check($host, $port, Addresses::of($host, self::$resolver));
    }

    /**
     * @param  list<string>  $addresses
     * @return array{host?: string, port?: string}
     */
    private static function check(string $host, int $port, array $addresses): array
    {
        $problems = [];
        if ((bool) config('eduksx.mail.smtp_names_only', false) && ! self::isFullName($host)) {
            $problems['host'] = 'Bitte den vollständigen Namen des Servers angeben, zum Beispiel smtp.schule.example. Eine IP-Adresse ist nicht erlaubt.';
        } elseif (array_any($addresses, Addresses::isForbidden(...))) {
            $problems['host'] = 'Dieser Server hat eine Adresse, die nie erlaubt ist.';
        } elseif (! (bool) config('eduksx.mail.smtp_private_hosts', false) && ! array_all($addresses, Addresses::isPublic(...))) {
            $problems['host'] = 'Dieser Server hat eine interne Adresse und ist nicht erlaubt. Einen eigenen Mailserver im Schulnetz gibt der Betrieb frei (EDUKSX_MAIL_SMTP_PRIVATE_HOSTS).';
        }
        if (! in_array($port, self::ports(), true)) {
            $problems['port'] = 'Dieser Port ist nicht erlaubt. Möglich: '.implode(', ', self::ports()).'.';
        }

        return $problems;
    }

    /** Vollständiger Servername mit Endung aus Buchstaben; auch Schreibweisen einer IP-Adresse wie «127.1» oder «0x7f.1» fallen weg. */
    private static function isFullName(string $host): bool
    {
        return strlen($host) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/iD', $host) === 1;
    }

    /** @return list<int> */
    public static function ports(): array
    {
        return array_values(array_map('intval', (array) config('eduksx.mail.smtp_ports', [25, 465, 587, 2525])));
    }
}
