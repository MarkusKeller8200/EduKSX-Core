<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Vollständige Herkunft einer Zuweisung aus dem Claim (docs/KONZEPT-ROLLEN.md «Abgrenzung Ident und Core», E53; #148,
 * #159): Funktionsrolle, Geltungsbereiche (auch `pupil` und `relation`, die nie im Token stehen, E45), Gültigkeit,
 * Freigabe und Quellzuweisung einer Delegation. Ident führt sie; der Core ruft sie mit {@see IdentAccessClient} ab und
 * hält die Antwort kurz vor.
 *
 *     $origin = AccessOrigin::of($claim, 'a-52');        // null = nicht verfügbar: verweigern (R34)
 *     AccessOrigin::scopes($claim, 'a-52');              // ['pupil' => 'pupil-…'] für den Verweis (E45)
 *
 * Regeln:
 *
 * - Nur für Zuweisungen, die im Claim stehen, jetzt gelten und im Sperrstand nicht gesperrt sind: Eine Sperre geht
 *   immer vor, auch wenn die Antwort noch vorgehalten ist ({@see AccessState::allowed()}).
 * - Die Antwort muss zum Claim passen: dasselbe Konto, Zustand `active`, dieselbe Konfigurationsversion. Sonst gilt
 *   sie nicht.
 * - Vorgehalten wird höchstens bis zum Ablauf des Tokens (5 Minuten, R18), getrennt nach Organisation, Konto und
 *   Zuweisung. Der Schlüssel ist ein Fingerabdruck und nennt keine IDs.
 * - Ist Ident nicht erreichbar oder die Antwort unpassend, gibt es keine Herkunft; nichts davon wird vorgehalten.
 * - Im lokalen Betrieb ohne Ident liefert erst der lokale Baustein der Etappe 2b die Herkunft; bis dahin null.
 *
 * @experimental
 */
final class AccessOrigin
{
    private const PREFIX = 'eduksx.access.origin.';

    /**
     * Herkunft der Zuweisung nach `spec/v2/access-assignment`; null, wenn sie nicht verfügbar ist oder nicht gilt.
     *
     * @return array<string, mixed>|null
     */
    public static function of(RoleClaim $claim, string $assignmentId): ?array
    {
        if (! AccessState::enabled() || AccessState::localUnconfirmed() || AccessState::local() || ! self::current($claim, $assignmentId)) {
            return null;
        }
        $key = self::key($claim, $assignmentId);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            /** @var array<string, mixed> $cached */
            return $cached;
        }
        $seconds = $claim->expiresAt->getTimestamp() - CarbonImmutable::now('UTC')->getTimestamp();
        if ($seconds <= 0) {
            return null;
        }
        try {
            $origin = IdentAccessClient::assignment($claim->organizationId, $assignmentId);
        } catch (IdentAccessFailed $e) {
            Log::warning('eduksx.access_origin.failed', ['reason' => $e->getMessage()]);

            return null;
        }
        if (! self::fits($origin, $claim)) {
            Log::warning('eduksx.access_origin.failed', ['reason' => 'Herkunft passt nicht zum Claim.']);

            return null;
        }
        Cache::put($key, $origin, min($seconds, RoleClaim::MAX_LIFETIME));

        return $origin;
    }

    /**
     * Geltungsbereiche der Zuweisung laut Herkunft (Typ → ID), auch `pupil` und `relation` (E45); null, wenn die
     * Herkunft nicht verfügbar ist – dann ist der Verweis nicht aufgelöst und es wird verweigert (R34).
     *
     * @return array<string, string>|null
     */
    public static function scopes(RoleClaim $claim, string $assignmentId): ?array
    {
        $origin = self::of($claim, $assignmentId);
        if ($origin === null || ! is_array($origin['scopes'] ?? null)) {
            return null;
        }
        $scopes = [];
        foreach ($origin['scopes'] as $type => $id) {
            if (! is_string($type) || ! is_string($id) || ! ScopeTypes::has($type)) {
                return null;
            }
            $scopes[$type] = $id;
        }

        return $scopes;
    }

    /** Vorgehaltene Herkunft einer Zuweisung verwerfen (z. B. nach einer Änderung im Inspektor). */
    public static function forget(RoleClaim $claim, string $assignmentId): void
    {
        Cache::forget(self::key($claim, $assignmentId));
    }

    /** Steht die Zuweisung im Claim, gilt sie jetzt und ist sie nicht gesperrt? */
    private static function current(RoleClaim $claim, string $assignmentId): bool
    {
        foreach (AccessState::allowed($claim) as $entry) {
            if ($entry->assignment === $assignmentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Passt die Antwort zum Claim: dasselbe Konto, aktiv, dieselbe Konfigurationsversion?
     *
     * @param  array<string, mixed>  $origin
     */
    private static function fits(array $origin, RoleClaim $claim): bool
    {
        $actor = $origin['actor'] ?? null;

        return is_array($actor) && ($actor['subject'] ?? null) === $claim->subject
            && ($origin['state'] ?? null) === 'active'
            && ($origin['configuration_version'] ?? null) === $claim->version;
    }

    private static function key(RoleClaim $claim, string $assignmentId): string
    {
        return self::PREFIX.hash('sha256', $claim->organizationId."\n".$claim->subject."\n".$assignmentId);
    }
}
