<?php

namespace EduKSX\Core\System;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Update aus der Administration anstossen, nur beim Selbst-Hosting (#98, Entscheid vom 01.01.2027; Architektur KONZEPT-SELBSTHOSTING
 * §4.2, SH-E5). Ab Werk aus: `EDUKSX_UPDATE_JOBS=true` und `EDUKSX_UPDATE_JOBS_PATH` setzt die EduKSX-Suite.
 *
 * Der Core prüft Recht, frischen Faktor und Version und legt einen **Auftrag** als Datei im gemeinsamen Volume ab. Ausführen kann ihn nur
 * der Update-Dienst der Suite: Er prüft Image, Digest und Signatur selbst, sichert, tauscht aus und geht bei einem Fehler zurück. Das Modul
 * hat nie Zugriff auf Docker, und der Auftrag nennt kein Image.
 *
 *     UpdateJobs::request($request, '1.4.2');          // gleiche Hauptversion
 *     UpdateJobs::request($request, '2.0.0', major: true);   // neue Hauptversion nur mit eigener Bestätigung
 *
 * Dateien: `auftraege/<id>.json` schreibt der Core, `stand/<id>.json` der Update-Dienst:
 * `{"id": "…", "state": "running|done|failed|rolled_back", "at": "2027-01-01T02:00:00Z"}`.
 *
 * Fehler kommen als ValidationException mit deutscher Meldung.
 *
 * @experimental
 */
final class UpdateJobs
{
    /** Recht der Instanz; das Modul nennt es im Manifest als privilegiert. */
    public const RIGHT = 'system.update';

    /** So lange wartet ein Auftrag auf den Update-Dienst; danach gilt er nicht mehr. */
    public const HOURS = 24;

    public const STATES = ['waiting', 'running', 'done', 'failed', 'rolled_back', 'expired'];

    public static function enabled(): bool
    {
        return config('eduksx.system.update_jobs', false) === true && self::path() !== null;
    }

    /**
     * Auftrag für die neuste veröffentlichte Version ablegen ({@see UpdateCheck}); eine andere nimmt der Core nicht an.
     *
     * @return string ID des Auftrags
     */
    public static function request(Request $request, string $target, bool $major = false): string
    {
        $actor = self::actor($request);
        $status = UpdateCheck::status();
        if (! $status['newer'] || $status['latest'] !== $target) {
            self::deny('version', 'Diese Version steht nicht zur Verfügung. Bitte die Seite neu laden.');
        }
        if ($status['kind'] === 'major' && ! $major) {
            self::deny('major', 'Das ist eine neue Hauptversion. Bitte die Hinweise zur Version lesen und eigens bestätigen.');
        }
        $lock = Cache::lock('eduksx.system.update_job', 30);
        if (! $lock->get()) {
            self::deny('version', 'Ein anderer Auftrag wird gerade angelegt.');
        }
        try {
            $current = self::current();
            if ($current !== null && in_array($current['state'], ['waiting', 'running'], true)) {
                self::deny('version', 'Ein Update ist schon beauftragt oder läuft.');
            }
            $id = (string) Str::uuid7();
            $now = CarbonImmutable::now('UTC');
            self::write($id, ['schema' => 1, 'id' => $id, 'type' => 'update', 'module' => Module::key(), 'current_version' => $status['installed'], 'target_version' => $target,
                'major' => $status['kind'] === 'major', 'created_at' => $now->format('Y-m-d\TH:i:s\Z'), 'expires_at' => $now->addHours(self::HOURS)->format('Y-m-d\TH:i:s\Z')]);
            try {
                self::log('system.update_requested', $actor, $id, ['from' => $status['installed'], 'to' => $target, 'kind' => (string) $status['kind']]);
            } catch (Throwable $e) {
                @unlink(self::file('auftraege', $id));   // ohne Nachweis kein Auftrag
                throw $e;
            }

            return $id;
        } finally {
            $lock->release();
        }
    }

    /** Auftrag zurückziehen, solange der Update-Dienst noch nicht begonnen hat. */
    public static function cancel(Request $request, string $id): void
    {
        $actor = self::actor($request);
        $current = self::current();
        if ($current === null || $current['id'] !== $id || $current['state'] !== 'waiting' || ! @unlink(self::file('auftraege', $id))) {
            self::deny('version', 'Dieser Auftrag lässt sich nicht mehr zurückziehen.');
        }
        self::log('system.update_cancelled', $actor, $id, ['to' => $current['target_version']]);
    }

    /**
     * Letzter Auftrag mit seinem Stand, für die Seite «System»; ohne handelnde Person (sie steht im Sicherheitsprotokoll).
     *
     * @return array{id: string, target_version: string, created_at: CarbonImmutable, state: string}|null `state`: einer aus {@see STATES}
     */
    public static function current(): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        $files = glob(self::path().'/auftraege/*.json') ?: [];
        rsort($files);   // UUID v7: neuste zuerst
        foreach ($files as $file) {
            $job = self::read($file);
            $id = basename($file, '.json');
            if ($job === null || ! Str::isUuid($id) || ($job['id'] ?? null) !== $id || ! is_string($job['target_version'] ?? null) || preg_match('/^\d+\.\d+\.\d+$/D', $job['target_version']) !== 1) {
                continue;
            }
            $created = rescue(fn (): CarbonImmutable => CarbonImmutable::parse((string) ($job['created_at'] ?? '')), null, false);
            if (! $created instanceof CarbonImmutable) {
                continue;
            }
            $state = self::read(self::file('stand', $id))['state'] ?? null;   // vom Update-Dienst; nur bekannte Werte, nie sein Text
            if ($state === 'running' && $created->addHours(2 * self::HOURS)->isPast()) {
                $state = 'failed';   // der Update-Dienst meldet sich nicht mehr: sperrt keinen neuen Auftrag
            }
            if (! in_array($state, ['running', 'done', 'failed', 'rolled_back'], true)) {
                $state = $created->addHours(self::HOURS)->isPast() ? 'expired' : 'waiting';
            }

            return ['id' => $id, 'target_version' => $job['target_version'], 'created_at' => $created, 'state' => $state];
        }

        return null;
    }

    private static function actor(Request $request): Authenticatable
    {
        if (! self::enabled()) {
            self::deny('version', 'Updates lassen sich hier nicht anstossen. Sie gehören zum Betrieb.');
        }
        $actor = $request->user();
        if (! $actor instanceof Authenticatable || ! Gate::forUser($actor)->allows(self::RIGHT)) {
            self::deny('version', 'Für diesen Schritt fehlt das Recht.');
        }
        $passkey = Schema::hasTable(Passkeys::TABLE) && Passkeys::count((string) $actor->getAuthIdentifier()) > 0;
        if ($passkey ? ! StepUp::isFreshWithPasskey($request) : ! StepUp::isFresh($request)) {
            self::deny('version', $passkey ? 'Bitte zuerst mit dem Passkey bestätigen.' : 'Bitte zuerst mit dem zweiten Faktor bestätigen.');
        }
        if (! SecurityLog::installed()) {
            self::deny('version', 'Dieser Schritt lässt sich nicht protokollieren und ist darum gesperrt.');
        }

        return $actor;
    }

    /** @param  array<string, mixed>  $job */
    private static function write(string $id, array $job): void
    {
        $file = self::file('auftraege', $id);
        $part = $file.'.neu';
        if ((! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0770, true)) || @file_put_contents($part, json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX) === false
            || ! @chmod($part, 0640) || ! @rename($part, $file)) {   // umbenennen: der Update-Dienst liest nie eine halbe Datei
            throw new RuntimeException('Der Auftrag liess sich nicht ablegen. Bitte den Ordner EDUKSX_UPDATE_JOBS_PATH prüfen.');
        }
    }

    /** @return array<array-key, mixed>|null */
    private static function read(string $file): ?array
    {
        $content = is_file($file) && ! is_link($file) && (int) filesize($file) <= 10_000 ? @file_get_contents($file) : false;
        $data = $content !== false ? json_decode($content, true) : null;

        return is_array($data) ? $data : null;
    }

    private static function file(string $folder, string $id): string
    {
        return self::path().'/'.$folder.'/'.$id.'.json';
    }

    private static function path(): ?string
    {
        $path = config('eduksx.system.update_jobs_path');

        return is_string($path) && str_starts_with($path, '/') && is_dir($path) ? rtrim($path, '/') : null;
    }

    /** @param  array<string, string>  $details */
    private static function log(string $action, Authenticatable $actor, string $id, array $details): void
    {
        $by = (string) $actor->getAuthIdentifier();
        SecurityLog::step($action, ['type' => 'update_job', 'id' => $id], 'ok', null, $details + (Str::isUuid($by) ? [] : ['by' => $by]), null, new Actor('user', Str::isUuid($by) ? $by : null));
    }

    private static function deny(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
