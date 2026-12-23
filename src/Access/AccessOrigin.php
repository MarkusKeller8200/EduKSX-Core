<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Module;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Vollständige Herkunft einer Zuweisung aus dem Claim (docs/KONZEPT-ROLLEN.md «Abgrenzung Ident und Core», E53; #148,
 * #159): Funktionsrolle, Geltungsbereiche (auch `pupil` und `relation`, die nie im Token stehen, E45), Gültigkeit,
 * Freigabe und Quellzuweisung einer Delegation. Ident führt sie; der Core ruft sie mit {@see IdentAccessClient} ab.
 *
 *     AccessOrigin::scopes($claim, 'a-52');              // ['pupil' => 'pupil-…'] für den Verweis (E45); kurz vorgehalten
 *     AccessOrigin::of($claim, 'a-52');                  // ganze Herkunft für den Inspektor; immer frisch von Ident
 *
 * null heisst immer: nicht verfügbar oder gilt nicht – der Aufrufer verweigert (R34).
 *
 * Regeln:
 *
 * - Nur für Zuweisungen, die im Claim stehen, jetzt gelten und im Sperrstand nicht gesperrt sind: Eine Sperre geht
 *   immer vor, auch wenn etwas vorgehalten ist ({@see AccessState::allowed()}). Ist der Sperrstand veraltet, gibt es
 *   keine Herkunft (R38, E66).
 * - Die Antwort muss zum Claim passen: derselbe Akteur (bei Gästen die Gastsitzung), Zustand `active`, dieselbe
 *   Konfigurationsversion, jetzt gültig. Sonst gilt sie nicht.
 * - Vorgehalten werden nur die Geltungsbereiche und was es braucht, um sie erneut gegen den Claim zu prüfen
 *   (Datenminimierung) – nie die ganze Antwort, nie die Freigabe. Höchstens bis zum Ablauf des Tokens (5 Minuten, R18)
 *   und der Zuweisung, getrennt nach Modul, Organisation, Akteur, Zuweisung und Konfigurationsversion. Jeder Treffer
 *   wird erneut gegen den Claim geprüft. Der Schlüssel ist ein Fingerabdruck und nennt keine IDs.
 * - Der Speicher ist wählbar (`eduksx.access_state.origin_store`); ohne Angabe der Standard-Cache der Anwendung. Er
 *   darf nicht ohne getrennte Präfixe mit anderen Anwendungen geteilt werden.
 * - Ist Ident nicht erreichbar oder die Antwort unpassend, gibt es keine Herkunft; nichts davon wird vorgehalten.
 * - Eine im Modul vergebene Rolle (`origin` = `module`, #509) hat keine Funktionsrolle; ihre Antwort wird nie vorgehalten.
 * - Im lokalen Betrieb ohne Ident kommt die Herkunft in derselben Struktur aus den lokalen Zuweisungen
 *   ({@see LocalClaim::origin()}, R44) und wird nicht vorgehalten.
 *
 * @experimental
 */
final class AccessOrigin
{
    private const PREFIX = 'eduksx.access.origin.';

    /**
     * Ganze Herkunft der Zuweisung nach `spec/v2/access-assignment`, für die Erklärung im Inspektor. Immer frisch von
     * Ident und nie vorgehalten; Ident protokolliert jeden Abruf. Der Aufrufer prüft vorher das Recht des Inspektors
     * (`access.inspector.use`); diese Methode prüft es nicht.
     *
     * @return array<string, mixed>|null
     */
    public static function of(RoleClaim $claim, string $assignmentId): ?array
    {
        return self::current($claim, $assignmentId) ? self::fetch($claim, $assignmentId) : null;
    }

    /**
     * Geltungsbereiche der Zuweisung laut Herkunft (Typ → ID), auch `pupil` und `relation` (E45); null, wenn die
     * Herkunft nicht verfügbar ist – dann ist der Verweis nicht aufgelöst und es wird verweigert (R34).
     *
     * @return array<string, string>|null
     */
    public static function scopes(RoleClaim $claim, string $assignmentId): ?array
    {
        if (! self::current($claim, $assignmentId)) {
            return null;
        }
        if (AccessState::sourceOf($claim) === AccessState::LOCAL) {
            // lokal liegt die Zuweisung in der eigenen Datenbank: nichts vorhalten
            $origin = self::fetch($claim, $assignmentId);

            return $origin === null ? null : self::cleanScopes($origin['scopes'] ?? null);
        }
        $key = self::key($claim, $assignmentId);
        $kept = self::store()->get($key);
        if (is_array($kept)) {
            if (self::fits($kept, $claim)) {
                return self::cleanScopes($kept['scopes'] ?? null);
            }
            self::store()->forget($key);   // passt nicht (mehr) zum Claim: verwerfen und neu holen
        }
        $origin = self::fetch($claim, $assignmentId);
        $scopes = $origin === null ? null : self::cleanScopes($origin['scopes'] ?? null);
        if ($origin === null || $scopes === null) {
            return null;
        }
        $now = CarbonImmutable::now('UTC')->getTimestamp();
        $seconds = min($claim->expiresAt->getTimestamp() - $now, RoleClaim::MAX_LIFETIME);
        if (is_string($origin['valid_until'] ?? null)) {
            $seconds = min($seconds, CarbonImmutable::parse($origin['valid_until'])->getTimestamp() - $now);
        }
        // eine Modulzuweisung gilt nur für die ganze Organisation: Es gibt nichts aufzulösen, darum nichts vorhalten (Architektur VM23 a)
        if ($seconds > 0 && ($origin['origin'] ?? ClaimEntry::FUNCTION) !== ClaimEntry::MODULE) {
            // nur was der Core braucht: Geltungsbereiche und die Angaben für die erneute Prüfung gegen den Claim
            self::store()->put($key, array_intersect_key($origin, array_flip(['actor', 'state', 'configuration_version', 'valid_from', 'valid_until', 'scopes'])), $seconds);
        }

        return $scopes;
    }

    /** Vorgehaltene Geltungsbereiche einer Zuweisung verwerfen (z. B. nach einer Änderung im Inspektor). */
    public static function forget(RoleClaim $claim, string $assignmentId): void
    {
        self::store()->forget(self::key($claim, $assignmentId));
    }

    /**
     * Herkunft bei Ident (lokal: aus den eigenen Zuweisungen) holen und gegen den Claim prüfen; null, wenn sie nicht verfügbar ist oder nicht passt.
     *
     * @return array<string, mixed>|null
     */
    private static function fetch(RoleClaim $claim, string $assignmentId): ?array
    {
        try {
            $origin = AccessState::sourceOf($claim) === AccessState::LOCAL ? LocalClaim::origin($claim->organizationId, $assignmentId) : IdentAccessClient::assignment($claim->organizationId, $assignmentId);
        } catch (IdentAccessFailed $e) {
            Log::warning('eduksx.access_origin.failed', ['reason' => $e->getMessage()]);

            return null;
        }
        if ($origin === null) {
            return null;
        }
        if (! self::fits($origin, $claim) || ! self::sameOrigin($origin, $claim, $assignmentId)) {
            Log::warning('eduksx.access_origin.failed', ['reason' => 'Herkunft passt nicht zum Claim.']);

            return null;
        }

        return $origin;
    }

    /**
     * Darf es für diese Zuweisung jetzt eine Herkunft geben: Sperrstand ein und aktuell (lokal bestätigt); die Zuweisung
     * steht im Claim, gilt und ist nicht gesperrt?
     */
    private static function current(RoleClaim $claim, string $assignmentId): bool
    {
        if (! AccessState::enabled() || AccessState::localUnconfirmed() || ! AccessSession::accepts($claim) || AccessState::isStale($claim->organizationId, AccessState::sourceOf($claim))) {
            return false;
        }
        foreach (AccessState::allowed($claim) as $entry) {
            if ($entry->assignment === $assignmentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Passt die Herkunft zum Claim: derselbe Akteur (Art und Kennung; bei Gästen die Gastsitzung), aktiv, dieselbe
     * Konfigurationsversion, jetzt gültig?
     *
     * @param  array<array-key, mixed>  $origin
     */
    private static function fits(array $origin, RoleClaim $claim): bool
    {
        $actor = $origin['actor'] ?? null;
        $subject = $claim->actor === RoleClaim::GUEST ? $claim->sessionId : $claim->subject;
        if (! is_array($actor) || ($actor['type'] ?? null) !== $claim->actor || $subject === null || ($actor['subject'] ?? null) !== $subject
            || ($origin['state'] ?? null) !== 'active' || ($origin['configuration_version'] ?? null) !== $claim->version) {
            return false;
        }
        try {
            $now = CarbonImmutable::now('UTC');
            $from = is_string($origin['valid_from'] ?? null) ? CarbonImmutable::parse($origin['valid_from']) : null;
            $until = is_string($origin['valid_until'] ?? null) ? CarbonImmutable::parse($origin['valid_until']) : null;
        } catch (Throwable) {
            return false;
        }

        return $from !== null && $from->lessThanOrEqualTo($now) && ($until === null || $now->lessThan($until));
    }

    /**
     * Nennt die Antwort dieselbe Art der Zuweisung wie der Claim: aus einer Funktion oder im Modul vergeben (VM20, VM23 a)?
     *
     * @param  array<array-key, mixed>  $origin
     */
    private static function sameOrigin(array $origin, RoleClaim $claim, string $assignmentId): bool
    {
        foreach ($claim->entries as $entry) {
            if ($entry->assignment === $assignmentId && $entry->origin !== ($origin['origin'] ?? ClaimEntry::FUNCTION)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string>|null null, wenn die Geltungsbereiche nicht lesbar sind
     */
    private static function cleanScopes(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $scopes = [];
        foreach ($value as $type => $id) {
            if (! is_string($type) || ! is_string($id) || ! ScopeTypes::has($type)) {
                return null;
            }
            $scopes[$type] = $id;
        }

        return $scopes;
    }

    private static function store(): Repository
    {
        $store = config('eduksx.access_state.origin_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    private static function key(RoleClaim $claim, string $assignmentId): string
    {
        return self::PREFIX.hash('sha256', implode("\n", [Module::key(), $claim->organizationId, $claim->actor, $claim->subject, (string) $claim->sessionId, $assignmentId, $claim->version]));
    }
}
