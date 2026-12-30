<?php

namespace EduKSX\Core\Accounts;

/**
 * Was die Benutzerverwaltung von einem Konto sieht (#95, KONZEPT-ANMELDUNG §5): feste Feldliste. Bewusst ohne letzte
 * Anmeldung, ohne Einzelheiten zu Passkeys und ohne Geräte; ein Export gehört nicht dazu.
 *
 * @experimental
 */
final readonly class ManagedAccount
{
    /**
     * @param  list<string>  $roles  Bezeichnungen der Rollen für die Anzeige
     * @param  string|null  $lockReason  Schlüssel aus {@see AccountManagement::LOCK_REASONS} oder ein eigener des Moduls, nie Freitext; ihn sieht nur, wer sperren darf
     * @param  bool  $secondFactor  hat das Konto irgendeinen zweiten Faktor? Nie, welchen
     * @param  bool  $privileged  `AccountRank::of($id, $rechteDerLetzten7Tage) > AccountRank::NORMAL`: hat es privilegierte, besonders schützenswerte oder erhöht geschützte Rechte, in **irgendeiner** Organisation oder auf der Plattform, oder hatte es solche in den
     *                            letzten 7 Tagen? Dann hat es mindestens Rang 2 ({@see AccountRank}). Im Zweifel true
     * @param  bool  $emergency  Notfallkonto; ohne Vorgabe, damit das Modul es nicht vergisst
     * @param  bool  $unlockable  false, wenn die Sperre nicht hier endet (z. B. von Ident oder nach Ablauf einer Frist)
     */
    public function __construct(
        public string $id,
        public ?string $organizationId,
        public string $name,
        public string $email,
        public array $roles,
        public bool $locked,
        public ?string $lockReason,
        public bool $secondFactor,
        public bool $privileged,
        public bool $emergency,
        public bool $unlockable,
    ) {}

    /** @internal Unbekanntes (z. B. Freitext) erscheint als `other` */
    public function withLockReason(?string $reason): self
    {
        $reason = $reason === null || preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $reason) === 1 ? $reason : 'other';

        return new self($this->id, $this->organizationId, $this->name, $this->email, $this->roles, $this->locked, $reason, $this->secondFactor, $this->privileged, $this->emergency, $this->unlockable);
    }
}
