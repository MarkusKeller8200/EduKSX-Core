<?php

namespace EduKSX\Core\Mail;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * Mail-Protokoll ohne Inhalt (#53, KONZEPT-ADMIN AD11), herausgelöst aus dem Glossary (`App\Support\MailLog`, #463):
 * was wurde wann an wen (maskiert) versendet, was wartet oder ist fehlgeschlagen.
 *
 * Gespeichert: Zeitpunkt, Art (Klassenname der Mail), maskierte Adresse, Ergebnis, Versandweg (Mailer bzw. Bezeichnung
 * der Verbindung, #89) und bei Fehlern nur ein fester Fehlerschlüssel (Kurzname der Ausnahme, `errorKind()`, #214).
 * **Nie** gespeichert oder angezeigt: Inhalt, Betreff, Links, volle Adressen, Fehlermeldungen (können Adressen
 * enthalten). Auch beim Lesen gilt das: Altbestand (Tabelle stammt ursprünglich aus dem Glossary) zeigt nur
 * Fehlerschlüssel und maskierte Adressen. Frist 90 Tage (`eduksx:mailprotokoll --prune`, täglich im Zeitplan von Core).
 *
 * Empfänger sind auch maskiert Personendaten: {@see overview()} liefert sie nur mit dem eigenen Recht {@see RECIPIENTS} (#390,
 * Architektur KONZEPT-MODULVORLAGE MV3, DZ9). Das Modul führt es in seinem Berechtigungsmanifest als eigenes Recht, nie als Teil von
 * `administration.access`. Fehlt es dort, fehlt das Feld.
 *
 * Core hört auf `MessageSent` und `JobFailed`, sobald die Tabelle angelegt ist
 * (php artisan vendor:publish --tag=eduksx-mail-migrations). Bezeichnungen der Arten legt das Modul fest:
 *
 *     'mail_log' => ['kinds' => ['InvitationMail' => 'Einladung', 'TestMail' => 'Testmail']],
 *
 * @experimental
 */
final class MailLog
{
    /** Recht für das Feld `an` in {@see overview()} (MV3, #390). */
    public const RECIPIENTS = 'mail_recipients.read';

    /** Längste Frist in Tagen (E3-3). */
    public const MAX_DAYS = 90;

    public const STATUSES = ['sent', 'failed'];

    /** Fehlerschlüssel, wenn sich die Art des Fehlers nicht sicher bestimmen lässt. */
    public const UNKNOWN_ERROR = 'Fehler';

    /** Erlaubte Form eines Fehlerschlüssels: Kurzname einer Klasse, kein Freitext (#214). */
    private const ERROR_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,79}$/';

    /** Endung eines Klassennamens, der ohne Namensraum als Ausnahme gilt (Altbestand, Kurznamen). */
    private const ERROR_SUFFIX = '/(Exception|Error|Failed|Rejected|Denied)$/';

    private static ?bool $installed = null;

    /** Versendete Mail protokollieren (Ereignis `MessageSent`). */
    public static function sent(MessageSent $event): void
    {
        $class = (string) ($event->data['__laravel_mailable'] ?? $event->data['__laravel_notification'] ?? 'Mail');
        $to = array_map(fn (Address $a): string => self::mask($a->getAddress()), $event->message->getTo());
        $mailer = is_string($event->data['mailer'] ?? null) ? $event->data['mailer'] : (string) config('mail.default');
        self::write(class_basename($class), implode(', ', $to), 'sent', null, MailConnections::labelForMailer($mailer));
    }

    /** Fehlgeschlagene Mail in der Warteschlange (nach allen Versuchen); Empfänger unbekannt, ohne Fehlermeldung. */
    public static function failed(JobFailed $event): void
    {
        $name = (string) ($event->job->payload()['displayName'] ?? '');
        if (! self::isMailJob($name)) {
            return;
        }
        self::write(class_basename($name), '–', 'failed', self::errorKind($event->exception), MailConnections::labelForMailer((string) config('mail.default')));
    }

    /**
     * Fester Fehlerschlüssel statt Fehlermeldung (#214): Kurzname der Ausnahmeklasse, sonst `Fehler`. Aus einem Text
     * (z. B. `failed_jobs.exception` oder Altbestand) zählt nur das erste Wort, und nur wenn es eine Ausnahmeklasse
     * ist (bekannte Klasse) oder wie eine heisst (endet auf Exception, Error, Failed, Rejected oder Denied). So wird
     * nie ein Wort aus einer Meldung, etwa ein Name, zum Schlüssel.
     */
    public static function errorKind(Throwable|string|null $error): ?string
    {
        if ($error === null) {
            return null;
        }
        $class = $error instanceof Throwable ? $error::class : strtok(trim($error), ": \t\r\n");
        $class = is_string($class) ? $class : '';
        $kind = class_basename($class);
        if (preg_match(self::ERROR_PATTERN, $kind) !== 1) {
            return self::UNKNOWN_ERROR;
        }
        $isThrowable = $error instanceof Throwable || (str_contains($class, '\\') && is_a($class, Throwable::class, true));

        return $isThrowable || preg_match(self::ERROR_SUFFIX, $kind) === 1 ? $kind : self::UNKNOWN_ERROR;
    }

    /** m***@schule.ch */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', mb_strtolower(trim($email)), 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    /** Empfänger für die Anzeige: schon maskierte Adressen bleiben, alles andere (Altbestand) wird maskiert (#214). */
    private static function maskedRecipients(string $recipients): string
    {
        $parts = array_map(function (string $part): string {
            $part = trim($part);

            return $part === '' || $part === '–' || preg_match('/^.?\*\*\*@[^@\s]*$/u', $part) === 1 ? $part : self::mask($part);
        }, explode(',', $recipients));

        return implode(', ', $parts);
    }

    /** Bezeichnung einer Art für die Anzeige (`eduksx.mail_log.kinds`), sonst der Klassenname. */
    public static function label(string $kind): string
    {
        $kinds = (array) config('eduksx.mail_log.kinds', []);

        return isset($kinds[$kind]) ? (string) $kinds[$kind] : $kind;
    }

    /** Gehört ein Auftrag der Warteschlange zu einer Mail (Namensräume `eduksx.mail_log.namespaces`)? */
    public static function isMailJob(string $displayName): bool
    {
        foreach ((array) config('eduksx.mail_log.namespaces', []) as $namespace) {
            if (is_string($namespace) && $namespace !== '' && str_starts_with($displayName, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Für die Systemseite des Moduls: wartende und fehlgeschlagene Aufträge mit Mails, zuletzt versendete. Den maskierten Empfänger
     * (`an`) enthalten die versendeten nur, wenn die Person das Recht {@see RECIPIENTS} hat (`empfaenger` true); ohne Angabe zählt das
     * angemeldete Konto, auf dem Server und in Aufträgen also nie.
     *
     * @return array{empfaenger: bool, wartend: list<array<string, mixed>>, fehlgeschlagen: list<array<string, mixed>>, versendet: list<array<string, mixed>>}
     */
    public static function overview(int $limit = 50, ?Authenticatable $user = null): array
    {
        $user ??= Auth::user();
        $recipients = $user !== null && Gate::forUser($user)->allows(self::RECIPIENTS);
        $name = function (string $payload): string {
            $data = json_decode($payload, true);

            return is_array($data) ? (string) ($data['displayName'] ?? '') : '';
        };

        $waiting = [];
        if (Schema::hasTable('jobs')) {
            foreach (DB::table('jobs')->orderBy('id')->limit(200)->get(['id', 'payload', 'attempts', 'available_at', 'created_at']) as $job) {
                $n = $name((string) $job->payload);
                if (self::isMailJob($n)) {
                    $waiting[] = ['id' => (int) $job->id, 'art' => self::label(class_basename($n)), 'versuche' => (int) $job->attempts,
                        'angelegt' => date('c', (int) $job->created_at), 'naechster' => date('c', (int) $job->available_at)];
                }
            }
        }
        $failed = [];
        if (Schema::hasTable('failed_jobs')) {
            foreach (DB::table('failed_jobs')->orderByDesc('failed_at')->limit(100)->get(['uuid', 'payload', 'exception', 'failed_at']) as $job) {
                $n = $name((string) $job->payload);
                if (self::isMailJob($n)) {
                    // nur die Art des Fehlers (Klassenname), nicht die Meldung – sie kann Adressen enthalten
                    $failed[] = ['uuid' => (string) $job->uuid, 'art' => self::label(class_basename($n)),
                        'fehler' => self::errorKind((string) $job->exception) ?? self::UNKNOWN_ERROR, 'am' => (string) $job->failed_at];
                }
            }
        }
        $sent = DB::table(self::table())->orderByDesc('id')->limit($limit)->get(['id', 'created_at', 'kind', 'status', 'mailer', 'error', ...($recipients ? ['recipient'] : [])])->map(fn (object $r): array => [
            'id' => (int) $r->id, 'am' => (string) $r->created_at, 'art' => self::label((string) $r->kind),
            ...($recipients ? ['an' => self::maskedRecipients((string) $r->recipient)] : []), 'ergebnis' => (string) $r->status,
            'weg' => (string) $r->mailer, 'fehler' => self::errorKind($r->error === null ? null : (string) $r->error),
        ])->all();

        return ['empfaenger' => $recipients, 'wartend' => $waiting, 'fehlgeschlagen' => $failed, 'versendet' => array_values($sent)];
    }

    /** Fehlgeschlagener Auftrag gehört zu einer Mail? (Schutz für Wiederholen/Verwerfen in der Systemseite) */
    public static function isFailedMail(string $uuid): bool
    {
        $payload = DB::table('failed_jobs')->where('uuid', $uuid)->value('payload');
        $data = is_string($payload) ? json_decode($payload, true) : null;

        return self::isMailJob(is_array($data) ? (string) ($data['displayName'] ?? '') : '');
    }

    /** Einträge älter als die Frist löschen (90 Tage, nie länger; Adminseiten E3-3, #680); liefert die Anzahl. */
    public static function prune(?int $days = null): int
    {
        $days = min(self::MAX_DAYS, max(1, $days ?? (int) config('eduksx.mail_log.retention_days', self::MAX_DAYS)));

        return DB::table(self::table())->where('created_at', '<', now()->subDays($days))->delete();
    }

    /** Tabelle angelegt (Migration veröffentlicht)? Einmal je Prozess geprüft. */
    public static function installed(): bool
    {
        if (self::$installed === null) {
            try {
                self::$installed = Schema::hasTable(self::table());
            } catch (Throwable) {
                return false;   // keine Datenbank erreichbar: nichts merken, später erneut prüfen
            }
        }

        return self::$installed;
    }

    /** Nur für Tests und nach der Migration: Prüfung der Tabelle vergessen. */
    public static function flush(): void
    {
        self::$installed = null;
    }

    public static function table(): string
    {
        return (string) config('eduksx.mail_log.table', 'mail_log');
    }

    /** @param  string|null  $error  nur ein Schlüssel aus `errorKind()` */
    private static function write(string $kind, string $recipient, string $status, ?string $error, string $mailer): void
    {
        if (! config('eduksx.mail_log.enabled', true) || ! self::installed()) {
            return;
        }
        try {
            DB::table(self::table())->insert([
                'created_at' => now(), 'kind' => mb_substr($kind, 0, 80), 'recipient' => mb_substr($recipient, 0, 255),
                'status' => $status, 'mailer' => mb_substr($mailer, 0, 20),
                'error' => $error,
            ]);
        } catch (Throwable) {
            // Protokoll darf den Versand nie stören
        }
    }
}
