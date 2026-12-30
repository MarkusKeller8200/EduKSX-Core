<?php

namespace EduKSX\Core\Security;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\RowSecurity;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Plattform-Administration über mehrere Organisationen (DB-Standard B1 Regel 2, B5; #566): der eigene, protokollierte Weg neben
 * {@see RowSecurity}. Nur für Befehle auf dem Server, nie für Anfragen oder Aufträge der Warteschlange: Der Zugang mit `BYPASSRLS`
 * steht nicht in der Umgebung der Anwendung, sondern nur in jener des Befehls. Der Eintrag im Sicherheitsprotokoll entsteht vor der
 * Abfrage; ohne ihn läuft sie nicht.
 *
 *     AcrossOrganizations::run('GS-2026-17', 'terms_count', fn (Connection $db) => $db->table('terms')->count());
 *
 * @experimental
 */
final class AcrossOrganizations
{
    /**
     * @template T
     *
     * @param  string  $reference  Auftrag oder Geschäftsnummer, keine Personendaten
     * @param  string  $purpose  kurzer Schlüssel des Zwecks, z. B. `terms_count`
     * @param  Closure(Connection): T  $work
     * @return T
     */
    public static function run(string $reference, string $purpose, Closure $work): mixed
    {
        if (! app()->runningInConsole()) {
            throw new RuntimeException('Abfragen über alle Organisationen laufen nur als Befehl auf dem Server.');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._\/:#-]{0,79}$/', $reference) !== 1 || preg_match('/^[a-z][a-z0-9_]{0,59}$/', $purpose) !== 1) {
            throw new InvalidArgumentException('Auftrag (höchstens 80 Zeichen, keine Personendaten) und Zweck (a bis z, Ziffern, _) angeben.');
        }
        if (! SecurityLog::installed()) {
            throw new RuntimeException('Ohne Sicherheitsprotokoll keine Abfrage über alle Organisationen.');
        }
        if (DB::connection()->transactionLevel() > 0 && ! app()->runningUnitTests()) {
            throw new RuntimeException('Nicht innerhalb einer offenen Transaktion: Der Eintrag im Protokoll könnte zurückrollen.');
        }
        $name = config('eduksx.database.platform_connection');
        $name = is_string($name) && $name !== '' ? $name : null;
        /** @var Connection $db */
        $db = DB::connection($name);
        $allowed = ! RowSecurity::supported($db) || RowSecurity::bypassed($name);
        SecurityLog::step('access.across_organizations', null, $allowed ? 'ok' : 'denied', null, ['purpose' => $purpose], $reference, Actor::console());
        if (! $allowed) {
            throw new RuntimeException('Dieser Datenbankzugang sieht nur eine Organisation (EDUKSX_PLATFORM_CONNECTION, B5).');
        }

        return $work($db);
    }
}
