<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Settings\Settings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Protokollierter Notfallzugriff des Super-Admins auf besonders schützenswerte Rechte (#66, Folge von #52; KONZEPT-ROLLEN
 * RO3). Entscheid 06.12.2026:
 *
 * - nur der Super-Admin, mit frischem Step-up (#50) und Grund bzw. Auftragsreferenz; keine zweite Person
 * - je Organisation und höchstens 60 Minuten, endet von selbst (Ablauf jede Minute im Zeitplan)
 * - Beginn, Ende, Ablauf und die erste Nutzung jedes Rechts stehen im Sicherheitsprotokoll
 * - jeder Schritt löst EmergencyAccessChanged aus: Das Modul meldet damit den Admins der Organisation (Mails gehören
 *   dem Modul)
 *
 * Welche Organisation eine Anfrage betrifft, setzt das Modul wie beim Debug: OrganizationContext::set(…).
 * Gespeichert in der Einstellung `eduksx.access.emergency` (Baustein Einstellungen).
 *
 * Veraltet (#316, Entscheid 18.12.2026): nur noch für Module im alten Modell bis zum Umstieg. Im neuen Rollenmodell
 * gilt {@see EmergencyGrants} mit Meldung und Sichtung; ein Konto nutzt nie beide Wege.
 *
 * @deprecated Ab Rollenmodell: {@see EmergencyGrants}. Entfällt mit dem Umstieg des letzten Moduls.
 *
 * @experimental
 */
final class EmergencyAccess
{
    public const SETTING = 'eduksx.access.emergency';

    public const MAX_MINUTES = 60;

    /**
     * Für den Baustein Einstellungen (ServiceProvider).
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'type' => 'text', 'max' => 20000, 'default' => '', 'group' => 'system',
            'label' => 'Notfallzugriff auf besonders schützenswerte Rechte',
            'hint' => 'Wird über den Notfallzugriff gesetzt, nicht von Hand.',
        ];
    }

    /**
     * Notfallzugriff beginnen. Fehler als ValidationException mit deutscher Meldung (Feld `emergency`).
     */
    public static function start(Request $request, Authenticatable $user, string $organizationId, string $reason, int $minutes = self::MAX_MINUTES): CarbonImmutable
    {
        if (! Abilities::isSuperAdmin($user)) {
            self::deny('Den Notfallzugriff kann nur der Super-Admin auslösen.');
        }
        if (! StepUp::isFresh($request)) {
            self::deny('Bitte zuerst die Aktion mit dem zweiten Faktor bestätigen (Step-up).');
        }
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            self::deny('Der Notfallzugriff dauert höchstens '.self::MAX_MINUTES.' Minuten.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            self::deny('Ein Grund bzw. eine Auftragsreferenz ist Pflicht.');
        }
        if (! Str::isUuid($organizationId)) {
            self::deny('Der Notfallzugriff gilt je Organisation.');
        }

        $userId = self::id($user);
        $organizationId = strtolower($organizationId);
        $until = CarbonImmutable::now('UTC')->addMinutes($minutes)->startOfSecond();
        $grants = self::grants();
        $grants[self::key($userId, $organizationId)] = ['until' => $until->toIso8601ZuluString(), 'used' => []];
        $actor = self::actor($userId);
        self::store($grants, $actor);
        SecurityLog::record('access.emergency_started', $organizationId, ['minutes' => $minutes, 'until' => $until->toIso8601ZuluString()], $reason, $actor);
        EmergencyAccessChanged::dispatch($userId, $organizationId, 'started', $until, $reason);

        return $until;
    }

    /** Notfallzugriff vorzeitig beenden. */
    public static function end(Authenticatable $user, string $organizationId, string $reason = 'beendet'): bool
    {
        $userId = self::id($user);
        $organizationId = strtolower($organizationId);
        $grants = self::grants();
        if (! isset($grants[self::key($userId, $organizationId)])) {
            return false;
        }
        unset($grants[self::key($userId, $organizationId)]);
        $actor = self::actor($userId);
        self::store($grants, $actor);
        SecurityLog::record('access.emergency_ended', $organizationId, [], $reason, $actor);
        EmergencyAccessChanged::dispatch($userId, $organizationId, 'ended', null, $reason);

        return true;
    }

    /**
     * Abgelaufene Notfallzugriffe entfernen und den Ablauf protokollieren (Zeitplan jede Minute).
     *
     * @return list<string> Schlüssel «Person|Organisation»
     */
    public static function expire(): array
    {
        $grants = self::grants();
        $now = CarbonImmutable::now('UTC');
        $expired = [];
        foreach ($grants as $key => $grant) {
            if (CarbonImmutable::parse($grant['until'])->lessThanOrEqualTo($now)) {
                $expired[] = $key;
                unset($grants[$key]);
            }
        }
        if ($expired !== []) {
            self::store($grants, Actor::system());
            foreach ($expired as $key) {
                [$userId, $organizationId] = explode('|', $key, 2);
                SecurityLog::record('access.emergency_expired', $organizationId, ['user_id' => $userId], 'Frist abgelaufen', Actor::system());
                EmergencyAccessChanged::dispatch($userId, $organizationId, 'expired', null, null);
            }
        }

        return $expired;
    }

    /** Ende des laufenden Notfallzugriffs der Person für die Organisation (bzw. die aus dem Context), sonst null. */
    public static function until(Authenticatable $user, ?string $organizationId = null): ?CarbonImmutable
    {
        $organizationId ??= OrganizationContext::current();
        if (! is_string($organizationId) || $organizationId === '') {
            return null;
        }
        $grant = self::grants()[self::key(self::id($user), strtolower($organizationId))] ?? null;
        if ($grant === null) {
            return null;
        }
        $until = CarbonImmutable::parse($grant['until']);

        return $until->isFuture() ? $until : null;
    }

    /**
     * Darf der Super-Admin dieses Recht jetzt über den Notfallzugriff nutzen? Die erste Nutzung jedes Rechts kommt ins
     * Sicherheitsprotokoll.
     */
    public static function allows(Authenticatable $user, string $ability, ?string $organizationId = null): bool
    {
        $organizationId ??= OrganizationContext::current();
        if (! is_string($organizationId) || self::until($user, $organizationId) === null) {
            return false;
        }
        $userId = self::id($user);
        $organizationId = strtolower($organizationId);
        $grants = self::grants();
        $key = self::key($userId, $organizationId);
        $grant = $grants[$key] ?? null;
        if ($grant !== null && ! in_array($ability, $grant['used'], true)) {
            $grant['used'][] = $ability;
            $grants[$key] = $grant;
            $actor = self::actor($userId);
            self::store($grants, $actor);
            SecurityLog::record('access.emergency_used', $organizationId, ['ability' => $ability], null, $actor);
        }

        return true;
    }

    /** @return array<string, array{until: string, used: list<string>}> «Person|Organisation» → Ende und genutzte Rechte */
    public static function grants(): array
    {
        try {
            $settings = app(Settings::class);
            if (! array_key_exists(self::SETTING, $settings->definitions())) {
                return [];
            }
            $decoded = json_decode($settings->string(self::SETTING), true);
        } catch (Throwable) {
            return [];
        }
        $grants = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $grant) {
            if (is_string($key) && is_array($grant) && is_string($grant['until'] ?? null)) {
                $grants[$key] = ['until' => $grant['until'], 'used' => array_values(array_filter((array) ($grant['used'] ?? []), 'is_string'))];
            }
        }

        return $grants;
    }

    /** @param  array<string, array{until: string, used: list<string>}>  $grants */
    private static function store(array $grants, Actor $actor): void
    {
        ksort($grants);
        app(Settings::class)->set([self::SETTING => $grants === [] ? '' : (string) json_encode($grants, JSON_UNESCAPED_SLASHES)], $actor->id);
    }

    private static function key(string $userId, string $organizationId): string
    {
        return $userId.'|'.$organizationId;
    }

    private static function id(Authenticatable $user): string
    {
        return strtolower((string) $user->getAuthIdentifier());
    }

    private static function actor(string $userId): Actor
    {
        return new Actor('admin', Str::isUuid($userId) ? $userId : null);
    }

    private static function deny(string $message): never
    {
        throw ValidationException::withMessages(['emergency' => $message]);
    }
}
