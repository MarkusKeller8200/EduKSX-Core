<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Zwei Notfallkonten für den Ausfall des Anbieters (KONZEPT-ANMELDUNG NK1–NK6, #352): sind sie bereit, und wer erfährt davon?
 * Sie gehören keiner Person. Anlegen, Zurücksetzen, Sperren und Entfernen nur mit `eduksx:notfallkonto`.
 *
 * - Bereit ist ein Konto, das besteht, nicht gesperrt und nicht verknüpft ist und einen zweiten Faktor hat: Einmalcode oder Passkey.
 *   Ein synchronisierbarer Passkey ist nicht zulässig (NK3).
 * - Jede Änderung und jede Anmeldung steht im Sicherheitsprotokoll und geht an die Funktionsadressen aus
 *   `eduksx.federation.emergency_contacts`. Ein Fehler beim Versand hält nichts auf; er steht im Protokoll (`breakglass.notice_failed`)
 *   und unter {@see health()} auf der Systemseite.
 * - Fallen Protokoll und Meldung zugleich aus, hält eine Datei ausserhalb der Datenbank nur den Zeitpunkt fest (#549); sie erscheint auf
 *   der Systemseite und als Kennzahl, damit der Betrieb den Vorgang nach NK4 von Hand nachführt.
 *
 * @experimental
 */
final class EmergencyAccess
{
    public const NUMBERS = [1, 2];

    /** Ereignisse mit eigenem Eintrag `breakglass.*` und eigener Meldung. */
    public const EVENTS = ['created', 'reset', 'locked', 'removed', 'login', 'code_failed'];

    /** Diese Ereignisse hält auch ein gestörtes Protokoll nicht auf; die Meldung geht trotzdem hinaus. */
    private const NEVER_HELD = ['locked', 'login', 'code_failed'];

    /** Das Modul meldet ein Notfallkonto, das weder 1 noch 2 ist: Es gibt genau zwei (NK1), darum erst recht melden. */
    public const OTHER = 0;

    /** Meldung zu falschen Codes höchstens einmal je Stunde und Konto. */
    private const FAILED_NOTICE_SECONDS = 3600;

    /** So lange zeigt die Systemseite einen Fehler beim Versand. */
    private const NOTICE_DAYS = 30;

    /** Einträge von {@see noticeFailed()} in diesem Prozess: Mit der Warteschlange «sync» meldet sich ein Fehler sonst zweimal. */
    private static int $noticesFailed = 0;

    /** @return list<string> die eingetragenen Funktionsadressen, je einmal und nur gültige */
    public static function contacts(): array
    {
        $raw = config('eduksx.federation.emergency_contacts');
        $addresses = array_map(fn (string $address): string => Str::lower(trim($address)), explode(',', is_string($raw) ? $raw : ''));

        return array_values(array_unique(array_filter($addresses, fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)));
    }

    /** Zwei verschiedene Funktionsadressen (NK5)? Ein Notfallkonto selbst hat nie eine: Sein Anmeldename ist keine Adresse. */
    public static function contactsReady(): bool
    {
        return count(self::contacts()) >= count(self::NUMBERS);
    }

    /**
     * Beide Notfallkonten bereit? Voraussetzung für `federated` und `mixed` (NK1). Ein Modul ohne {@see EmergencyAccounts} muss die Anzahl
     * nennen können ({@see PasskeyEnforcementAccounts}); sonst lässt sich nicht feststellen, dass es zwei sind.
     */
    public static function ready(AccountResolver&ModeAccounts $accounts): bool
    {
        if (! $accounts->emergencyAccountsReady()) {
            return false;
        }
        if ($accounts instanceof EmergencyAccounts) {
            $ids = array_map(fn (int $number): string => strtolower((string) $accounts->emergencyAccount($number)?->getAuthIdentifier()), self::NUMBERS);

            return self::contactsReady() && count(array_unique($ids)) === count(self::NUMBERS) && array_filter(self::NUMBERS, fn (int $number): bool => self::problem($accounts, $number) !== null) === [];
        }

        return $accounts instanceof PasskeyEnforcementAccounts && $accounts->readyEmergencyAccounts() >= count(self::NUMBERS);
    }

    /**
     * Warum ist dieses Notfallkonto nicht bereit? Null, wenn es bereit ist.
     *
     * @return 'missing'|'locked'|'linked'|'synced_passkey'|'factor'|null
     */
    public static function problem(AccountResolver&EmergencyAccounts $accounts, int $number): ?string
    {
        $account = $accounts->emergencyAccount($number);
        if ($account === null || ! $accounts->isEmergency($account)) {
            return 'missing';
        }
        $id = (string) $account->getAuthIdentifier();
        $passkeys = Schema::hasTable(Passkeys::TABLE)
            ? DB::table(Passkeys::TABLE)->whereRaw('lower(account_id) = ?', [strtolower($id)])->pluck('backup_eligible')->map(fn (mixed $synced): bool => (bool) $synced)->all() : [];

        return match (true) {
            $accounts->isLocked($account) => 'locked',
            IdentityLinks::isLinked($id) => 'linked',
            in_array(true, $passkeys, true) => 'synced_passkey',
            $passkeys === [] && ! $accounts->hasEmergencyCode($account) => 'factor',
            default => null,
        };
    }

    /** Bezeichnung in Meldungen. */
    public static function label(int $number): string
    {
        return $number === self::OTHER ? 'Nicht vorgesehenes Notfallkonto' : 'Notfallkonto '.$number;
    }

    /** Nummer eines Notfallkontos; null für jedes andere Konto. */
    public static function numberOf(EmergencyAccounts $accounts, Authenticatable $account): ?int
    {
        foreach (self::NUMBERS as $number) {
            $id = $accounts->emergencyAccount($number)?->getAuthIdentifier();
            if ($id !== null && strtolower((string) $id) === strtolower((string) $account->getAuthIdentifier())) {
                return $number;
            }
        }

        return null;
    }

    /** Passwort richtig, zweiter Faktor falsch: Der versiegelte Umschlag könnte geöffnet sein. Das Modul ruft es bei seiner Anmeldung auf. */
    public static function codeFailed(Authenticatable $account): void
    {
        $accounts = Federation::accounts();
        if (! $accounts instanceof EmergencyAccounts || ! $accounts->isEmergency($account)) {
            return;
        }
        $id = (string) $account->getAuthIdentifier();
        try {
            $notify = Cache::add('eduksx.emergency.failed.'.$id, true, self::FAILED_NOTICE_SECONDS);
        } catch (Throwable) {
            $notify = true;   // lieber einmal zu viel
        }
        self::record(self::numberOf($accounts, $account) ?? self::OTHER, $id, 'code_failed', new Actor('user', $id), notify: $notify);
    }

    /**
     * Eintrag und Meldung zu einem Ereignis; mit `$notify` false nur der Eintrag.
     *
     * @internal für {@see AuthMode} und `Access\EmergencyAccountSetup`
     */
    public static function record(int $number, string $accountId, string $event, ?Actor $actor = null, ?string $reference = null, bool $notify = true): void
    {
        try {
            if (SecurityLog::installed()) {
                $actor ??= new Actor('console');
                SecurityLog::step('breakglass.'.$event, ['type' => 'account', 'id' => $accountId], $event === 'code_failed' ? 'denied' : 'ok', null, ['number' => $number, 'mode' => AuthMode::current()], $reference,
                    $actor->id !== null && ! Str::isUuid($actor->id) ? Actor::system() : $actor);
            }
        } catch (Throwable $e) {
            if (! in_array($event, self::NEVER_HELD, true)) {
                throw $e;
            }
            self::critical('eduksx.emergency.not_logged', ['event' => $event, 'number' => $number, 'exception' => $e::class]);
        }
        if ($notify) {
            $at = CarbonImmutable::now()->toIso8601String();
            DB::afterCommit(fn () => self::notify($number, $event, $at));
        }
    }

    /** Meldung nicht eingereiht, nicht zugestellt oder zu wenig Adressen: Eintrag ohne Adresse und ohne Fehlertext. */
    public static function noticeFailed(int $number, string $event): void
    {
        self::$noticesFailed++;
        try {
            if (SecurityLog::installed()) {
                SecurityLog::step('breakglass.notice_failed', null, 'failed', null, ['number' => $number, 'event' => $event], null, Actor::system());

                return;
            }
        } catch (Throwable $e) {
            self::critical('eduksx.emergency.not_logged', ['event' => 'notice_failed', 'number' => $number, 'exception' => $e::class]);
        }
        self::markUnnoticed($number, $event);
    }

    /**
     * Zeitpunkte der letzten 30 Tage, an denen weder das Sicherheitsprotokoll noch die Meldung ein Ereignis festhielt (#549), älteste
     * zuerst. Gilt je Server: Die Datei liegt im Ablageordner, nicht in der Datenbank.
     *
     * @return list<CarbonImmutable>
     */
    public static function unnoticed(): array
    {
        $file = self::unnoticedFile();
        $since = CarbonImmutable::now()->subDays(self::NOTICE_DAYS)->getTimestamp();
        $lines = is_file($file) ? (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];

        return array_values(array_map(fn (string $line): CarbonImmutable => CarbonImmutable::createFromTimestampUTC((int) $line),
            array_filter($lines, fn (string $line): bool => ctype_digit($line) && (int) $line >= $since)));
    }

    /** Nur Zeitpunkte, höchstens die der letzten 30 Tage; Ereignis und Nummer stehen im Anwendungsprotokoll. */
    private static function markUnnoticed(int $number, string $event): void
    {
        self::critical('eduksx.emergency.unnoticed', ['event' => $event, 'number' => $number]);
        try {
            $file = self::unnoticedFile();
            File::ensureDirectoryExists(dirname($file), 0750);
            $times = array_map(fn (CarbonImmutable $at): int => $at->getTimestamp(), self::unnoticed());
            File::replace($file, implode("\n", array_unique([...array_slice($times, -99), CarbonImmutable::now()->getTimestamp()]))."\n", 0640);
        } catch (Throwable) {
            // auch die Ablage ist gestört: Es bleibt das Anwendungsprotokoll
        }
    }

    private static function unnoticedFile(): string
    {
        return storage_path('app/eduksx/notfallkonto-ausfall');
    }

    /** @param  array<string, int|string>  $context */
    private static function critical(string $message, array $context): void
    {
        try {
            Log::critical($message, $context);
        } catch (Throwable) {
            // ein gestörtes Anwendungsprotokoll hält die Anmeldung im Notfall nicht auf
        }
    }

    /**
     * Stand für die Systemseite: Status und fester Text je Zeile; leer, wenn das Modul seine Notfallkonten nicht über den Core führt.
     *
     * @return list<array{0: 'ok'|'warning'|'error', 1: string}>
     */
    public static function health(): array
    {
        $accounts = Federation::accounts();
        if (! $accounts instanceof EmergencyAccounts) {
            return [];
        }
        $needed = AuthMode::current() !== 'local';
        $problems = array_map(fn (int $number): ?string => self::problem($accounts, $number), array_combine(self::NUMBERS, self::NUMBERS));
        if (! $needed && array_unique($problems) === [1 => 'missing']) {
            return [['ok', 'nicht eingerichtet; nötig, bevor die Anmeldung nur noch über den Anbieter geht']];
        }
        $rows = [];
        foreach ($problems as $number => $problem) {
            $rows[] = [$problem === null ? 'ok' : ($needed ? 'error' : 'warning'), 'Notfallkonto '.$number.': '.self::describe($problem)];
        }
        if (! self::contactsReady()) {
            $rows[] = [$needed ? 'error' : 'warning', 'EDUKSX_EMERGENCY_CONTACTS braucht zwei verschiedene Funktionsadressen, mit Komma getrennt.'];
        }
        if (! SecurityLog::installed()) {
            $rows[] = [$needed ? 'error' : 'warning', 'Das Sicherheitsprotokoll fehlt: Anmeldungen der Notfallkonten werden nicht festgehalten. Bitte die Migrationen ausführen.'];
        }
        $unnoticed = self::unnoticed();
        if ($unnoticed !== []) {
            $rows[] = ['error', 'Sicherheitsprotokoll und Meldung sind in den letzten '.self::NOTICE_DAYS.' Tagen zugleich ausgefallen, zuletzt am '
                .$unnoticed[count($unnoticed) - 1]->setTimezone('Europe/Zurich')->format('d.m.Y, H:i').' Uhr. Bitte im Anwendungsprotokoll nachsehen (eduksx.emergency) und den Vorgang von Hand nachführen.'];
        }
        $failed = SecurityLog::installed() ? DB::table(SecurityLog::table())->where('action', 'breakglass.notice_failed')
            ->where('occurred_at', '>=', CarbonImmutable::now('UTC')->subDays(self::NOTICE_DAYS)->format('Y-m-d H:i:s'))->count() : 0;
        if ($failed > 0) {
            $rows[] = ['warning', 'Meldung an die Funktionsadressen in den letzten '.self::NOTICE_DAYS.' Tagen nicht zugestellt: '.$failed.'. Bitte Versand und Sicherheitsprotokoll prüfen.'];
        }

        return $rows;
    }

    /** @param  'missing'|'locked'|'linked'|'synced_passkey'|'factor'|null  $problem */
    public static function describe(?string $problem): string
    {
        return match ($problem) {
            null => 'bereit',
            'missing' => 'nicht eingerichtet',
            'locked' => 'gesperrt',
            'linked' => 'mit einem Anbieter verknüpft, das ist nicht zulässig',
            'synced_passkey' => 'hat einen Passkey, der sich übertragen lässt; das ist nicht zulässig, bitte zurücksetzen',
            'factor' => 'ohne zweiten Faktor, bitte zurücksetzen',
        };
    }

    /** Im Notfall ist vielleicht auch der Versand gestört: Kein Fehler hält die Anmeldung oder den Befehl auf. */
    private static function notify(int $number, string $event, string $at): void
    {
        $contacts = self::contacts();
        if (! self::contactsReady()) {
            self::noticeFailed($number, $event);   // eine Adresse allein genügt nicht (NK5)
        }
        foreach ($contacts as $address) {
            $before = self::$noticesFailed;
            try {
                Mail::to($address)->queue(new EmergencyNoticeMail($event, $number, $at));
            } catch (Throwable $e) {
                rescue(fn () => Log::warning('eduksx.emergency.notice_failed', ['exception' => $e::class]), report: false);   // nie der Text: er kann die Adresse nennen
                if (self::$noticesFailed === $before) {
                    self::noticeFailed($number, $event);
                }
            }
        }
    }
}
