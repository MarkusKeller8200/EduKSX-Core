<?php

namespace EduKSX\Core\Fetch;

use Closure;

/**
 * Eine Regel für IP-Adressen, zu denen sich der Server verbinden darf (#652): beim sicheren Abruf ({@see SafeFetch}) und beim
 * Mailserver (`SmtpHost`).
 *
 * @experimental
 */
final class Addresses
{
    /** Nie erlaubt, auch nicht für freigegebene interne Hosts: link-lokal, Metadatendienste, IPv4 in IPv6, 6to4, Teredo. */
    private const NEVER = ['169.254.0.0/16', '0.0.0.0/8', '168.63.129.16/32', '100.100.100.200/32', '192.0.0.192/32', 'fe80::/10', 'fd00:ec2::/32', 'fd20:ce::/32', '64:ff9b::/32', '::ffff:0:0/96', '::ffff:0:0:0/96', '::/96', '2002::/16', '2001::/32'];

    /** Zusätzlich zum Filter von PHP nicht öffentlich: Gruppenadressen, Messung und Dokumentation. */
    private const NOT_PUBLIC = ['224.0.0.0/3', '100.64.0.0/10', '192.0.0.0/24', '192.88.99.0/24', '198.18.0.0/15', '2001:db8::/32', '3fff::/20'];

    /**
     * Öffentliche Adresse: weder privat, lokal, reserviert noch link-lokal. Bei NAT64 (64:ff9b::/96), wie sie ein Server ohne IPv4
     * für jede IPv4-Adresse erhält, zählt die Adresse darin.
     */
    public static function isPublic(string $ip): bool
    {
        $ip = self::unwrap($ip);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! self::isForbidden($ip) && ! self::within($ip, self::NOT_PUBLIC)
            && (! str_contains($ip, ':') || self::within($ip, ['2000::/3']));
    }

    /** Auch mit einer Freigabe für interne Hosts nie erlaubt, z. B. der Metadatendienst eines Cloud-Anbieters. */
    public static function isForbidden(string $ip): bool
    {
        $ip = self::unwrap($ip);

        return @inet_pton($ip) !== (string) inet_pton('::1') && self::within($ip, self::NEVER);
    }

    /**
     * Alle Adressen eines Namens, IPv4 zuerst; eine IP-Adresse bleibt, wie sie ist. Leer: nicht gefunden.
     *
     * @param  (Closure(string): list<string>)|null  $resolver  Auflöser für Tests
     * @return list<string>
     */
    public static function of(#[\SensitiveParameter] string $host, ?Closure $resolver = null): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if (strlen($host) > 253 || str_contains($host, "\0")) {
            return [];   // kein Name; der Auflöser bräche mit einem Fehler ab
        }
        if ($resolver !== null) {
            return $resolver($host);
        }
        $addresses = gethostbynamel($host) ?: [];   // auch Einträge aus /etc/hosts
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function unwrap(string $ip): string
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP) !== false ? (string) inet_pton($ip) : '';

        return strlen($bytes) === 16 && str_starts_with($bytes, "\x00\x64\xff\x9b".str_repeat("\0", 8)) ? (string) inet_ntop(substr($bytes, 12)) : $ip;
    }

    /** @param  list<string>  $ranges  Bereiche als Adresse/Länge */
    private static function within(string $ip, array $ranges): bool
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false) {
            return true;   // nicht lesbar: wie gesperrt
        }
        foreach ($ranges as $range) {
            [$net, $length] = explode('/', $range);
            $base = (string) inet_pton($net);
            if (strlen($base) !== strlen($bytes)) {
                continue;
            }
            $full = intdiv((int) $length, 8);
            $mask = 0xFF << (8 - (int) $length % 8) & 0xFF;
            if (strncmp($bytes, $base, $full) === 0 && ($mask === 0 || (ord($bytes[$full] ?? "\0") & $mask) === (ord($base[$full] ?? "\0") & $mask))) {
                return true;
            }
        }

        return false;
    }
}
