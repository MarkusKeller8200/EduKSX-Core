<?php

namespace EduKSX\Core\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Server einer SMTP-Verbindung prüfen, bevor Core sich verbindet (#117, SSRF): Der Name wird einmal aufgelöst, jede
 * Adresse geprüft und dann genau eine davon verwendet; so kann ein DNS-Eintrag nicht zwischen Prüfung und Verbindung
 * auf eine interne Adresse umschwenken (DNS-Rebinding).
 *
 * - Interne, lokale und reservierte Adressen (127.0.0.0/8, 10/8, 172.16/12, 192.168/16, 169.254/16, 100.64/10, ::1,
 *   fc00::/7, fe80::/10 …) nur mit `eduksx.mail.smtp_private_hosts` = true (z. B. eigener Mailserver im Schulnetz).
 * - Ports nur aus `eduksx.mail.smtp_ports` (Vorgabe 25, 465, 587, 2525).
 * - Meldungen nennen weder Name noch Adresse (landen sonst über Ausnahmen im Log).
 *
 * @experimental
 */
final class SmtpHost
{
    /** @var (callable(string): list<string>)|null  Auflösung für Tests */
    private static $resolver = null;

    /** @param  (callable(string): list<string>)|null  $resolver */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** Geprüfte IP-Adresse für die Verbindung. */
    public static function resolve(string $host, int $port): string
    {
        if (! in_array($port, self::ports(), true)) {
            throw new TransportException('Der Port des SMTP-Servers ist nicht erlaubt (eduksx.mail.smtp_ports).');
        }
        $addresses = self::lookup($host);
        if ($addresses === []) {
            throw new TransportException('Der Name des SMTP-Servers lässt sich nicht auflösen.');
        }
        if (! (bool) config('eduksx.mail.smtp_private_hosts', false)) {
            foreach ($addresses as $ip) {
                if (! self::isPublic($ip)) {
                    throw new TransportException('Der SMTP-Server hat eine interne Adresse; erlaubt nur mit eduksx.mail.smtp_private_hosts.');
                }
            }
        }

        return $addresses[0];
    }

    /** Öffentliche Adresse (nicht privat, lokal oder reserviert)? */
    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // Lücken der PHP-Filter: geteilter Adressraum der Anbieter (100.64.0.0/10), IPv4 in IPv6 (::ffff:a.b.c.d)
        if (str_contains($ip, '.') && str_contains($ip, ':')) {
            return self::isPublic(substr($ip, (int) strrpos($ip, ':') + 1));
        }
        $long = ip2long($ip);

        return $long === false || ($long & 0xFFC00000) !== (100 << 24 | 64 << 16);
    }

    /** @return list<int> */
    public static function ports(): array
    {
        return array_values(array_map('intval', (array) config('eduksx.mail.smtp_ports', [25, 465, 587, 2525])));
    }

    /** @return list<string> */
    private static function lookup(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }
        if ($addresses === []) {
            $v4 = gethostbynamel($host);   // /etc/hosts, z. B. Dienste im Test
            $addresses = is_array($v4) ? $v4 : [];
        }

        return array_values(array_unique($addresses));
    }
}
