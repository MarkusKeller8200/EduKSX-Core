<?php

namespace EduKSX\Core\Mail;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Erreicht eine Mail jetzt überhaupt jemanden (#667)? Für Meldungen, auf die sich der Betrieb verlässt: Eine Mail in der
 * Warteschlange sagt nichts darüber, ob der Versandweg sie hinausgibt. Ob der Server sie annimmt und ob die Warteschlange läuft, prüft
 * die Klasse nicht; eine Kette mit mindestens einem echten Versandweg gilt als Versand.
 *
 * @internal
 */
final class MailDelivery
{
    /** Versandwege, die nichts hinausgeben. */
    private const LOCAL = ['array', 'log', 'null'];

    /** Gibt der eingestellte Versandweg Mails hinaus? */
    public static function sends(): bool
    {
        try {
            MailConnections::apply();   // eine Verbindung aus der Administration ersetzt den Versandweg der Umgebung

            return self::mailerSends((string) config('mail.default'));
        } catch (Throwable) {
            return false;   // gestörte Datenbank: lieber warnen, als einen laufenden Befehl abzubrechen
        }
    }

    /** Ginge eine Mail an diese Adresse jetzt hinaus, auch nach der Umleitung auf dev und test? */
    public static function reaches(string $address): bool
    {
        return self::sends() && ! MailRedirect::drops($address);
    }

    /** @param  list<string>  $seen  schon geprüfte Versandwege */
    private static function mailerSends(string $mailer, array $seen = []): bool
    {
        if ($mailer === '' || in_array($mailer, $seen, true)) {
            return false;
        }
        $transport = config("mail.mailers.{$mailer}.transport");
        if ($transport === 'eduksx') {   // Verbindung aus der Administration; «log» ist auch dort kein Versand
            // eigener Sicherungspunkt: Ein Fehler bricht auf PostgreSQL sonst eine laufende Transaktion des Aufrufers ab
            $connection = DB::transaction(fn (): ?MailConnection => MailConnection::query()->find((string) config("mail.mailers.{$mailer}.connection")));

            return $connection !== null && $connection->provider !== 'log';
        }
        if (! in_array($transport, ['failover', 'roundrobin'], true)) {
            return is_string($transport) && $transport !== '' && ! in_array($transport, self::LOCAL, true);
        }
        foreach ((array) config("mail.mailers.{$mailer}.mailers") as $next) {
            if (is_string($next) && self::mailerSends($next, [...$seen, $mailer])) {
                return true;
            }
        }

        return false;
    }
}
