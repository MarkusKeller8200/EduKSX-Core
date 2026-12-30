<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Module;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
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
 *   (Datenminimierung), verschlüsselt – nie die ganze Antwort, nie die Freigabe. Höchstens bis zum Ablauf des Tokens (5 Minuten, R18)
 *   und der Zuweisung, getrennt nach Modul, Organisation, Akteur, Zuweisung und Konfigurationsversion. Jeder Treffer
 *   wird erneut gegen den Claim geprüft. Der Schlüssel ist ein Fingerabdruck und nennt keine IDs.
 * - Der Speicher ist wählbar (`eduksx.access_state.origin_store`); ohne Angabe der Standard-Cache der Anwendung. Er
 *   darf nicht ohne getrennte Präfixe mit anderen Anwendungen geteilt werden.
 * - Ist Ident nicht erreichbar oder die Antwort unpassend, gibt es keine Herkunft; nichts davon wird vorgehalten.
 * - Eine im Modul vergebene Rolle (`origin` = `module`, #509) hat keine Funktionsrolle; ihre Antwort wird nie vorgehalten.
 * - Trägt ein Eintrag des Tokens `scopes_by_reference` (IA14), löst {@see AccessCheck} ihn hier auf; das Modul tut nichts dazu.
 * - Eine beendete Zuweisung (`expired`, `revoked`) nennt nur noch ihr Ende (IA16) und gibt nie etwas frei.
 * - Im lokalen Betrieb ohne Ident kommt die Herkunft in derselben Struktur aus den lokalen Zuweisungen
 *   ({@see LocalClaim::origin()}, R44) und wird nicht vorgehalten.
 *
 * @experimental
 */
final class AccessOrigin
{
    private const PREFIX = 'eduksx.access.origin.';

    /** Ident antwortet nicht: bis zum Ablauf keine Verweise auflösen (nennt weder Konto noch Zuweisung). */
    private const PAUSED = self::PREFIX.'paused';

    /** Dauer der Pause in Sekunden. */
    public const PAUSE = 10;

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
     * Herkunft nicht verfügbar ist oder zu einem Verweis im Token nicht passt – dann ist der Verweis nicht aufgelöst und es wird verweigert (R34).
     *
     * @return array<string, string>|null
     */
    public static function scopes(RoleClaim $claim, string $assignmentId): ?array
    {
        return self::lookup($claim, $assignmentId, false);
    }

    /**
     * @param  bool  $pausing  true: während {@see PAUSE} nicht nachfragen; Vorgehaltenes gilt weiter
     * @return array<string, string>|null
     */
    private static function lookup(RoleClaim $claim, string $assignmentId, bool $pausing): ?array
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
        $kept = self::open(self::store()->get($key));
        if ($kept !== null) {
            $scopes = self::fits($kept, $claim) ? self::cleanScopes($kept['scopes'] ?? null) : null;
            if ($scopes !== null && self::completes($claim, $assignmentId, $scopes)) {
                return $scopes;
            }
            self::store()->forget($key);   // passt nicht (mehr) zum Claim: verwerfen und neu holen
        }
        if ($pausing && (self::store()->get(self::PAUSED) === true || self::store()->get($key.'.failed') === true)) {
            return null;
        }
        $origin = self::fetch($claim, $assignmentId);
        $scopes = $origin === null ? null : self::cleanScopes($origin['scopes'] ?? null);
        if ($origin === null || $scopes === null || ! self::completes($claim, $assignmentId, $scopes)) {
            self::store()->put($key.'.failed', true, self::PAUSE);   // nur dass es scheiterte; der Schlüssel nennt keine IDs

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
            $kept = array_intersect_key($origin, array_flip(['actor', 'state', 'configuration_version', 'valid_from', 'valid_until', 'scopes']));
            self::store()->put($key, Crypt::encryptString((string) json_encode($kept, JSON_THROW_ON_ERROR)), $seconds);
        }

        return $scopes;
    }

    /**
     * Einträge per Verweis (`scopes_by_reference`, KONZEPT-IDENT IA14; #561) mit den vollständigen Geltungsbereichen. Lässt
     * sich einer nicht auflösen oder passt die Antwort nicht zum Token, bleibt er per Verweis und gibt damit kein Recht.
     * Nach einem Fehlschlag fragt der Core {@see PAUSE} Sekunden lang nicht mehr nach, für diese Zuweisung oder, wenn Ident
     * nicht antwortet, für keine; sonst wartete jede Prüfung einer Seite, und Ident protokollierte jeden Abruf.
     *
     * @internal für {@see AccessCheck}
     *
     * @param  list<ClaimEntry>  $entries  geltende, nicht gesperrte Einträge ({@see AccessState::allowed()})
     * @param  list<string>|null  $assignments  nur diese Zuweisungen; null = alle
     * @return list<ClaimEntry>
     */
    public static function resolve(RoleClaim $claim, array $entries, ?array $assignments = null): array
    {
        $found = [];
        foreach ($entries as $n => $entry) {
            if (! $entry->scopesByReference || ($assignments !== null && ! in_array($entry->assignment, $assignments, true))) {
                continue;
            }
            if (! array_key_exists($entry->assignment, $found)) {
                $found[$entry->assignment] = self::lookup($claim, $entry->assignment, true);
            }
            if ($found[$entry->assignment] !== null) {
                $entries[$n] = $entry->withScopes($found[$entry->assignment]);
            }
        }

        return $entries;
    }

    /**
     * Nennt das Token die Zuweisung per Verweis: Ergänzt die Herkunft seine Geltungsbereiche nur um solche, die nie im
     * Token stehen (E45), und um mindestens einen davon? Ohne Verweis immer true.
     *
     * @param  array<string, string>  $scopes
     */
    private static function completes(RoleClaim $claim, string $assignmentId, array $scopes): bool
    {
        $rest = array_diff_key($scopes, array_flip(ScopeTypes::NEVER_IN_TOKEN));
        foreach ($claim->entries as $entry) {
            if ($entry->assignment !== $assignmentId || ! $entry->scopesByReference) {
                continue;
            }
            foreach ($entry->scopes as $type => $id) {
                if (! isset($rest[$type]) || ($type === 'organization' ? strtolower($rest[$type]) !== strtolower($id) : $rest[$type] !== $id)) {
                    return false;
                }
            }
            if (count($rest) !== count($entry->scopes) || count($rest) === count($scopes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Vorgehaltenes entschlüsseln; null, wenn nichts da oder es nicht lesbar ist (z. B. nach einem Wechsel von APP_KEY).
     *
     * @return array<array-key, mixed>|null
     */
    private static function open(mixed $kept): ?array
    {
        try {
            $kept = is_string($kept) ? json_decode(Crypt::decryptString($kept), true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            return null;
        }

        return is_array($kept) ? $kept : null;
    }

    /**
     * Abgelaufenes entfernen: Laravel löscht es im Cache-Treiber `database` erst beim nächsten Lesen, das nach der letzten
     * Anmeldung nie kommt. Stündlich, wie {@see IdentClaims::prune()}.
     *
     * @internal
     */
    public static function prune(): int
    {
        return IdentClaims::pruneStore(self::store()->getStore(), self::storeName(), [self::PREFIX]);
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
            if ($e->unreachable || $e->status === 429 || $e->status >= 500) {
                self::store()->put(self::PAUSED, true, self::PAUSE);
            }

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
        return Cache::store(self::storeName());
    }

    private static function storeName(): string
    {
        $store = config('eduksx.access_state.origin_store');

        return is_string($store) && $store !== '' ? $store : Cache::getDefaultDriver();
    }

    private static function key(RoleClaim $claim, string $assignmentId): string
    {
        return self::PREFIX.hash('sha256', implode("\n", [Module::key(), $claim->organizationId, $claim->actor, $claim->subject, (string) $claim->sessionId, $assignmentId, $claim->version]));
    }
}
