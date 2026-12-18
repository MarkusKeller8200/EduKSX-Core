<?php

namespace EduKSX\Core\Backup;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Download einer Sicherung, nur für den Umzug einer Instanz (KONZEPT-DATENSICHERUNG SI9–SI14, Rollenkonzept E78; #280).
 *
 * Ab Werk aus (`download`). Zuerst ein Auftrag mit Zweck «Umzug» und Geschäftsnummer: Er legt eine Kopie der
 * verschlüsselten Datei bereit (höchstens 1 Stunde, SI13) und gibt einen einmaligen Link zurück, der nur für dieselbe
 * Person gilt. Nach dem Versand ist die Kopie gelöscht. Obergrenze je 24 Stunden, jeder Versuch im
 * Sicherheitsprotokoll und als Alarm im Protokoll (`Log::alert`, KONZEPT-PROTOKOLLIERUNG §8). Recht und zweiter Faktor
 * (höchstens 10 Minuten) prüft die Middleware der Route.
 *
 * @experimental
 */
final class BackupDownload
{
    public const FOLDER = '.download';

    /** Einziger zulässiger Zweck (SI10). */
    public const PURPOSES = ['move'];

    private const MINUTES = 60;

    /**
     * Auftrag: Kopie bereitlegen und einmaligen Link ausstellen.
     *
     * @return array{token: string, expires_at: string}
     */
    public static function request(string $id, string $purpose, string $caseNumber, Actor $actor): array
    {
        $target = ['type' => 'backup', 'id' => $id];
        try {
            if (! BackupFeatures::enabled(BackupFeatures::DOWNLOAD)) {
                throw new BackupRefused('Download ist ausgeschaltet.', 'feature');
            }
            if (! in_array($purpose, self::PURPOSES, true)) {
                throw new BackupRefused('Download nur für den Umzug einer Instanz.', 'purpose');
            }
            if (preg_match(BackupWriter::REASON_PATTERN, $caseNumber) !== 1 || str_contains($caseNumber, '@')) {
                throw new BackupRefused('Geschäftsnummer fehlt oder enthält mehr als eine Nummer.', 'reason');
            }
            if ($actor->id === null) {
                throw new BackupRefused('Ohne angemeldete Person kein Download.', 'actor');
            }
            $file = BackupStore::file($id);
            if ($file === null || (BackupStore::manifest($id)['state'] ?? null) !== BackupEntry::PRESENT) {
                throw new BackupRefused('Sicherung nicht gefunden.', 'missing');
            }
            if (self::recent() >= self::limit()) {
                throw new BackupRefused('Obergrenze der Downloads erreicht; später erneut versuchen.', 'limit');
            }
        } catch (BackupRefused $e) {
            self::refused($target, $e->rule, $actor, $caseNumber);

            throw $e;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = CarbonImmutable::now('UTC')->addMinutes(self::MINUTES);
        $folder = BackupStore::directory().'/'.self::FOLDER;
        BackupStore::ensureDirectory($folder);
        $copy = $folder.'/'.hash('sha256', $token);
        if (! @copy($file, $copy.BackupStore::PARTIAL) || ! @rename($copy.BackupStore::PARTIAL, $copy)) {
            @unlink($copy.BackupStore::PARTIAL);
            SecurityLog::step('backup.download_requested', $target, 'failed', null, [], $caseNumber, $actor);

            throw new RuntimeException('Kopie für den Download konnte nicht angelegt werden.');
        }
        @chmod($copy, 0600);
        $meta = json_encode(['id' => $id, 'actor' => $actor->id, 'expires_at' => $expires->toIso8601ZuluString()]);
        file_put_contents($copy.'.json', (string) $meta, LOCK_EX);
        @chmod($copy.'.json', 0600);

        SecurityLog::step('backup.download_requested', $target, 'ok', null, ['purpose' => $purpose, 'expires_at' => $expires->toIso8601ZuluString()], $caseNumber, $actor);
        Log::alert('eduksx.backup.download', ['result' => 'requested']);

        return ['token' => $token, 'expires_at' => $expires->toIso8601ZuluString()];
    }

    /**
     * Link einlösen: Pfad der Kopie und Kennung, oder null (unbekannt, abgelaufen, andere Person). Danach gilt der
     * Link nicht mehr; die Kopie löscht {@see finish()} nach dem Versand.
     *
     * @return array{path: string, id: string}|null
     */
    public static function take(string $token, Actor $actor): ?array
    {
        $copy = BackupStore::directory().'/'.self::FOLDER.'/'.hash('sha256', $token);
        // den Link zuerst atomar beanspruchen: zwei gleichzeitige Abrufe lösen ihn nie beide ein
        $taken = $copy.'.taken';
        $meta = is_file($copy.'.json') && @rename($copy.'.json', $taken) ? json_decode((string) file_get_contents($taken), true) : null;
        @unlink($taken);
        $id = is_array($meta) && is_string($meta['id'] ?? null) ? $meta['id'] : null;
        $valid = $id !== null && is_file($copy)
            && hash_equals((string) ($meta['actor'] ?? ''), (string) $actor->id)
            && CarbonImmutable::parse((string) ($meta['expires_at'] ?? '1970-01-01'))->isFuture();
        if (! $valid) {
            @unlink($copy);
            self::refused($id === null ? null : ['type' => 'backup', 'id' => $id], 'link', $actor, null, 'backup.downloaded');

            return null;
        }

        return ['path' => $copy, 'id' => (string) $id];
    }

    /** Nach dem Versand: Kopie löschen, Ergebnis protokollieren (auch beim Abbruch). */
    public static function finish(string $path, string $id, bool $complete, Actor $actor): void
    {
        @unlink($path);
        SecurityLog::step('backup.downloaded', ['type' => 'backup', 'id' => $id], $complete ? 'ok' : 'failed', null, [], null, $actor);
        Log::alert('eduksx.backup.download', ['result' => $complete ? 'sent' : 'aborted']);
    }

    public static function limit(): int
    {
        return max(1, (int) config('eduksx.backups.download_limit', 2));
    }

    /** Aufträge der letzten 24 Stunden. */
    private static function recent(): int
    {
        return DB::table(SecurityLog::table())
            ->where('action', 'backup.download_requested')
            ->where('result', 'ok')
            ->where('occurred_at', '>=', now()->utc()->subDay()->toDateTimeString())
            ->count();
    }

    /** @param  array{type: string, id: string}|null  $target */
    private static function refused(?array $target, string $rule, Actor $actor, ?string $caseNumber, string $action = 'backup.download_requested'): void
    {
        $reason = $caseNumber !== null && preg_match(BackupWriter::REASON_PATTERN, $caseNumber) === 1 && ! str_contains($caseNumber, '@') ? $caseNumber : null;
        SecurityLog::step($action, $target, 'denied', null, ['rule' => $rule], $reason, $actor);
        Log::alert('eduksx.backup.download', ['result' => 'denied', 'rule' => $rule]);
    }
}
