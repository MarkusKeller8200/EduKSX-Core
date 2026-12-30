<?php

namespace EduKSX\Core\Service;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Zugelassene Zugriffe von Diensten im Protokoll `service_account_audit` (Rollenkonzept E33, E47, E118; #446), gleich für
 * Servicekonten des Moduls und Dienste mit Token von Ident:
 *
 * - Fachrecht: jeder Zugriff ein Eintrag mit Dienst, Organisation und Scope ({@see ACCESS}; mit einem besonders
 *   schützenswerten Recht {@see SENSITIVE}).
 * - Technisches Recht: höchstens ein Eintrag je Dienst, Organisation und Stunde ({@see USED}).
 *
 * Geschrieben wird vor der Antwort: Lässt sich der Eintrag nicht schreiben, gibt es keinen Zugriff. Nie Token, Adresse,
 * Pfad oder Inhalte. Nach Ablauf der Frist (E40, E81) entfernt sie der tägliche Lauf.
 *
 * @experimental
 */
final class ServiceAccessLog
{
    public const ACCESS = 'service.access';

    public const SENSITIVE = 'service.access_sensitive';

    public const USED = 'service.used';

    /** Frist je Art in Monaten, wie im Sicherheitsprotokoll. */
    public const KEEP_MONTHS = [self::ACCESS => 12, self::USED => 12, self::SENSITIVE => 60, 'ident_token.used' => 12, 'ident_token.rejected' => 12,
        'service.responsible_locked' => 12, 'service.rests' => 12, 'service.resumed' => 12, 'service.responsible_unlocked' => 12];

    private const RECORDED = 'eduksx.service_access_recorded';

    /**
     * Gibt dieser Scope nur technische Rechte? Massgebend ist das Manifest (Schema 2): Alle Rechte hinter dem Scope, auch die
     * in `scope_abilities` genannten, haben `category: technical` und weder `sensitive` noch `elevated` noch `audit`.
     * Kennt das Manifest keines davon, zählt die Liste `eduksx.service_accounts.technical_scopes`. Alles andere gilt als
     * Fachrecht.
     */
    public static function isTechnical(string $scope): bool
    {
        $abilities = config('eduksx.access.schema') !== null ? self::abilities($scope) : [];
        if ($abilities === []) {
            return in_array($scope, array_map(strval(...), (array) config('eduksx.service_accounts.technical_scopes', [])), true);
        }
        foreach ($abilities as $definition) {
            if (($definition['category'] ?? null) !== 'technical' || array_filter([$definition['sensitive'] ?? false, $definition['elevated'] ?? false, $definition['audit'] ?? false]) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Zugelassenen Zugriff festhalten. Durchläuft eine Anfrage die Middleware mehrmals (Gruppe und Route), steht derselbe
     * Scope nur einmal im Protokoll.
     *
     * @param  string|null  $needed  verlangter Scope; ohne Angabe zählen alle Scopes des Aufrufers
     *
     * @internal für die Middleware `eduksx.service-token`
     */
    public static function record(Request $request, ServiceCaller $caller, ?string $needed, ?ServiceAccountToken $token = null): void
    {
        $ident = $caller->kind === ServiceCaller::IDENT;
        $who = array_filter(['service' => $ident ? $caller->id : null, 'organization' => $caller->organizationId], fn (?string $value): bool => $value !== null);
        $write = fn (string $action, array $details) => ServiceAccounts::auditModel()::query()->create([
            'service_account_id' => $token?->service_account_id, 'token_id' => $token?->id,
            'actor_label' => $ident ? IdentServiceTokens::LABEL : 'Token', 'action' => $action, 'details' => $details, 'result' => 'ok',
        ]);

        $functional = array_values(array_filter($needed !== null ? [$needed] : $caller->scopes, fn (string $scope): bool => ! self::isTechnical($scope)));
        if ($functional !== []) {
            $recorded = (array) $request->attributes->get(self::RECORDED, []);
            $new = array_values(array_diff($functional, $recorded));
            if ($new !== []) {
                $write(array_filter($new, self::isSensitive(...)) !== [] ? self::SENSITIVE : self::ACCESS, $who + ['scopes' => $new]);
                $request->attributes->set(self::RECORDED, [...$recorded, ...$new]);
            }

            return;
        }
        $key = 'eduksx.service_access.'.hash('sha256', $caller->kind.'|'.$caller->id.'|'.$caller->organizationId);
        if (! Cache::add($key, 1, 3600)) {
            return;
        }
        try {
            $write(self::USED, $who);
        } catch (Throwable $e) {
            Cache::forget($key);   // sonst bliebe die ganze Stunde ohne Eintrag

            throw $e;
        }
    }

    /**
     * Zugriffe und vorübergehende Sperren der verantwortlichen Person (#560) nach Ablauf der Frist entfernen; läuft täglich. Verwaltung (Anlage, Token, Sperre), abgewiesene Aufrufe von
     * Servicekonten und Einträge des Moduls (`logUse()`) bleiben, ihre Aufbewahrung regelt das Modul.
     */
    public static function prune(): int
    {
        $table = (string) config('eduksx.service_accounts.tables.audit', 'service_account_audit');
        if (! Schema::hasTable($table)) {
            return 0;
        }
        $count = 0;
        foreach (self::KEEP_MONTHS as $action => $months) {
            $count += DB::table($table)->where('action', $action)->where('created_at', '<', CarbonImmutable::now()->subMonthsNoOverflow($months))->delete();
        }

        return $count;
    }

    private static function isSensitive(string $scope): bool
    {
        return array_filter(self::abilities($scope), fn (array $definition): bool => ($definition['sensitive'] ?? false) !== false) !== [];
    }

    /**
     * Rechte hinter einem Scope: jene mit passender Ressource und `scope_action` und jene aus `scope_abilities`. Ein dort
     * genanntes, im Manifest unbekanntes Recht steht als leere Angabe darin und gilt damit nie als technisch.
     *
     * @return list<array<mixed>>
     */
    private static function abilities(string $scope): array
    {
        $manifest = (array) config('eduksx.access.abilities', []);
        [$resource, $action] = array_pad(explode('.', substr((string) strstr($scope, ':'), 1), 2), 2, '');
        $found = [];
        foreach ($manifest as $name => $definition) {
            if (is_array($definition) && explode('.', (string) $name)[0] === $resource && ($definition['scope_action'] ?? null) === $action) {
                $found[(string) $name] = $definition;
            }
        }
        foreach ((array) (((array) config('eduksx.service_accounts.scope_abilities', []))[$scope] ?? []) as $name) {
            $found[(string) $name] = (array) ($manifest[(string) $name] ?? []);
        }

        return array_values($found);
    }
}
