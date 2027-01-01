<?php

namespace EduKSX\Core\Access;

use JsonSerializable;

/**
 * Entscheid der einheitlichen Prüfung mit Erklärung (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung»,
 * R27, #148). Erlaubt ist ein Zugriff nur, wenn mindestens ein vollständiger Weg zulässig ist; `$paths` nennt die
 * Herkunft jedes zulässigen Wegs, `$rejected` je verworfenem Weg den Grund. `$reason` ist bei einer Verweigerung der
 * Grund, der vor allen Wegen griff, sonst `no_path`. `$audit` sagt, ob der Entscheid protokollpflichtig ist (E33, E68;
 * {@see AccessAudit}).
 *
 * Die Erklärung (`explain()`) ist nur für den Inspektor der Rechteverwaltung gedacht; sie enthält Zuweisungs-IDs,
 * Rollen und Geltungsbereiche, aber keine Namen. Ins Protokoll gehört `forLog()`. An den Aufrufer geht nur «erlaubt»
 * oder «verweigert» – auch als JSON.
 *
 * @experimental
 */
final readonly class AccessDecision implements JsonSerializable
{
    /** Erlaubt. */
    public const ALLOWED = 'allowed';

    /** Manifest fehlt oder ist ungültig (R34). */
    public const MANIFEST_INVALID = 'manifest_invalid';

    /** Das Recht steht nicht im Manifest (R34). */
    public const UNKNOWN_ABILITY = 'unknown_ability';

    /** Recht des Plattformkontexts: gilt nur mit dem Claim der Plattform, nie aus einer Organisation (R45, E61). */
    public const PLATFORM = 'platform_context';

    /** Recht einer Organisation: gilt nie mit dem Claim der Plattform (R45, E61). */
    public const ORGANIZATION = 'organization_context';

    /** Rechte der Schutzklasse `system` hat nur der Plattformbetrieb, nie über eine Zuweisung (R8). */
    public const SYSTEM = 'system_protection';

    /** Die Art des Akteurs ist für dieses Recht nicht zugelassen (R16). */
    public const ACTOR = 'actor_not_allowed';

    /** Der Sperrstand ist veraltet: privilegierte und besonders schützenswerte Rechte werden verweigert (R38),
     * im Plattformkontext alle (E62). */
    public const STALE = 'state_stale';

    /** Der Sperrstand ist ausgeschaltet (`eduksx.access_state.enabled`); ohne ihn wird alles verweigert (R34). */
    public const STATE_DISABLED = 'state_disabled';

    /** Lokaler Betrieb ohne Ident ist in Produktion nicht eigens bestätigt (E59); verweigert. */
    public const LOCAL_UNCONFIRMED = 'local_not_confirmed';

    /** Die Rollen stammen nicht aus der Quelle dieser Sitzung (MX2 bis MX4); verweigert, kein Rückfall. */
    public const SOURCE = 'source_mismatch';

    /** Das Recht verlangt eine frische Bestätigung mit dem zweiten Faktor (R16). */
    public const STEP_UP = 'step_up_required';

    /** Erfassung ohne Konto (UT9): Für diesen Zugang ist das Recht nicht freigegeben, oder es hat sich seither geändert. */
    public const GUEST_ENTRY = 'guest_entry_inactive';

    /** Das Recht hat erhöhten Schutz (E77): Die Person ist nicht mit dem zweiten Faktor angemeldet. */
    public const SECOND_FACTOR = 'second_factor_required';

    /**
     * Eine Rolle aus Ident enthält das Recht, aber die Schule bzw. der Plattformbetrieb hat es dort noch nicht oder nicht
     * mehr in dieser Form freigegeben, oder der freigegebene Stand ist nicht bekannt (E113).
     */
    public const NOT_RELEASED = 'not_released';

    /** Das Recht hat erhöhten Schutz (E77 h): Im selben Geltungsbereich wirkt sein Grundrecht nicht. */
    public const BASE_MISSING = 'base_not_effective';

    /** Das Recht hat erhöhten Schutz (E77 k): Die Anfrage nennt keine gültigen Referenzen der Datensätze. */
    public const RECORDS_MISSING = 'records_missing';

    /** Der Zugriff ist protokollpflichtig, aber kein Protokoll ist angeschlossen oder es konnte nicht schreiben (E68). */
    public const AUDIT_UNAVAILABLE = 'audit_unavailable';

    /** Kein vollständiger Weg ist zulässig. */
    public const NO_PATH = 'no_path';

    /** Weg verworfen: Die Modulrolle kommt über eine Elternrolle, das Recht ist nicht vererbbar (R27). */
    public const NOT_INHERITABLE = 'not_inheritable';

    /** Weg verworfen: Eintrag aus einer Delegation, das Recht ist nicht delegierbar (E38). */
    public const NOT_DELEGABLE = 'not_delegable';

    /** Weg verworfen: Das Recht verlangt eine befristete Zuweisung (R16). */
    public const EXPIRY_REQUIRED = 'expiry_required';

    /** Weg verworfen: Die Zuweisung trägt einen Geltungsbereich, den das Recht nicht zulässt (R16). */
    public const SCOPE_TYPE = 'scope_type_not_allowed';

    /** Weg verworfen: Das Modul hat einen Geltungsbereich der Zuweisung für das Objekt nicht genannt (R34). */
    public const SCOPE_UNRESOLVED = 'scope_unresolved';

    /** Weg verworfen: Das Objekt liegt nicht in allen Geltungsbereichen der Zuweisung (R17, R21). */
    public const OUT_OF_SCOPE = 'out_of_scope';

    /**
     * @param  list<array{assignment: string, role: string, source_role: string, inherited: bool, delegated: bool, scopes: array<string, string>}>  $paths
     * @param  list<array{assignment: string, role: string, reason: string}>  $rejected
     */
    public function __construct(
        public bool $allowed,
        public string $reason,
        public string $ability,
        public array $paths = [],
        public array $rejected = [],
        public bool $audit = false,
    ) {}

    /**
     * Erklärung als Daten, nur für den Inspektor der Rechteverwaltung.
     *
     * @return array{allowed: bool, reason: string, ability: string, paths: list<array<string, mixed>>, rejected: list<array<string, string>>}
     */
    public function explain(): array
    {
        return ['allowed' => $this->allowed, 'reason' => $this->reason, 'ability' => $this->ability, 'paths' => $this->paths, 'rejected' => $this->rejected];
    }

    /**
     * Angaben für das Protokoll (Datenminimierung): Recht, Entscheid, Grund und die Zuweisungen der zulässigen Wege –
     * ohne verworfene Wege, Rollen und Geltungsbereiche.
     *
     * @return array{ability: string, allowed: bool, reason: string, assignments: list<string>}
     */
    public function forLog(): array
    {
        return ['ability' => $this->ability, 'allowed' => $this->allowed, 'reason' => $this->reason, 'assignments' => array_values(array_unique(array_column($this->paths, 'assignment')))];
    }

    /**
     * Als JSON geht nur «erlaubt» oder «verweigert» hinaus: Die Erklärung erreicht den Aufrufer nie versehentlich.
     *
     * @return array{allowed: bool}
     */
    public function jsonSerialize(): array
    {
        return ['allowed' => $this->allowed];
    }
}
