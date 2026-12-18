<?php

namespace EduKSX\Core\Backup;

use InvalidArgumentException;

/**
 * Schalter der Datensicherung je Modul (KONZEPT-DATENSICHERUNG SI9, #277): `list` ab Werk an; `create`, `download`
 * und `restore_command` aus. Gesetzt werden sie nur in der Konfiguration des Moduls bzw. vom Betrieb, nie über die
 * Oberfläche.
 *
 * - `create` erlaubt die Schaltfläche auf der Seite; der Befehl `eduksx:sicherung` auf dem Server braucht ihn nicht.
 * - `download` gilt nur, wenn zusätzlich ein öffentlicher Schlüssel gesetzt ist; Module mit besonders schützenswerten
 *   Personendaten (`eduksx.backups.sensitive`) brauchen dafür den zweiten, bewusst gesetzten Schalter
 *   `download_sensitive`. Beim Selbst-Hosting bleibt `download` aus (SI4).
 *
 * @experimental
 */
final class BackupFeatures
{
    public const LIST = 'list';

    public const CREATE = 'create';

    public const DOWNLOAD = 'download';

    public const RESTORE_COMMAND = 'restore_command';

    public const ALL = [self::LIST, self::CREATE, self::DOWNLOAD, self::RESTORE_COMMAND];

    public const DEFAULTS = [self::LIST => true, self::CREATE => false, self::DOWNLOAD => false, self::RESTORE_COMMAND => false];

    public static function enabled(string $feature): bool
    {
        if (! in_array($feature, self::ALL, true)) {
            throw new InvalidArgumentException("Unbekannter Schalter «{$feature}». Erlaubt: ".implode(', ', self::ALL));
        }
        $configured = (array) config('eduksx.backups.features', []);
        $on = ($configured[$feature] ?? self::DEFAULTS[$feature]) === true;
        if ($feature === self::DOWNLOAD && $on) {
            if ((bool) config('eduksx.backups.self_hosted', false)) {
                return false;
            }
            if ((bool) config('eduksx.backups.sensitive', false) && config('eduksx.backups.download_sensitive', false) !== true) {
                return false;
            }
        }

        return $on;
    }

    /** @return array<string, bool> */
    public static function all(): array
    {
        $out = [];
        foreach (self::ALL as $feature) {
            $out[$feature] = self::enabled($feature);
        }

        return $out;
    }
}
