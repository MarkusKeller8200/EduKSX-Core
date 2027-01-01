<?php

namespace EduKSX\Core\Accounts;

use DateTimeInterface;

/**
 * Was die Passkey-Pflicht von einem Konto wissen muss (#424, KONZEPT-ANMELDUNG §3d PP1, PP10). Nur zum Rechnen, nie zum
 * Anzeigen oder Speichern.
 *
 * @experimental
 */
final readonly class PasskeyAccount
{
    /** Personengruppe der Lernenden; für sie allein gilt {@see StudentPasskeys} (§3e, AN14). */
    public const STUDENT = 'student';

    /**
     * @param  list<string>  $groups  Personengruppen aus der führenden Quelle, nie eine Selbstangabe; leer, wenn das Modul keine führt
     * @param  bool  $selfRegistered  durch Selbstregistrierung entstanden (Stufen `approval` und `open`), nicht durch Einladung
     * @param  bool  $privileged  wie {@see ManagedAccount::$privileged}, also mindestens Rang 2 ({@see AccountRank}): im Zweifel true
     * @param  bool  $administrator  kann es das Modul verwalten? Mindestens ein solches Konto braucht vor dem Einschalten einen Passkey
     * @param  DateTimeInterface|null  $codeSince  seit wann der Einmalcode (TOTP) bestätigt ist; null = keiner. Ist nur bekannt, dass es ihn gibt: das Anlegen des Kontos.
     *                                             Einer, der erst nach dem Einschalten der Pflicht entstand, belegt die erste Einrichtung nicht
     * @param  DateTimeInterface|null  $addressChangedAt  letzte Änderung der Adresse, auch durch die Person selbst; null = nie, unbekannt = jetzt
     * @param  DateTimeInterface|null  $dutySince  nur, wenn das Konto **später** unter die Pflicht fiel (z. B. nicht mehr Lernende): Dann beginnt die Frist hier
     * @param  DateTimeInterface|null  $privilegedSince  seit wann privilegiert; null = unbekannt, dann zählt der Beginn der Frist
     * @param  DateTimeInterface|null  $unlockedAt  zuletzt entsperrt; die Zeit bis zur Sperre nach der Frist zählt frühestens ab hier
     */
    public function __construct(
        public string $id,
        public ?string $organizationId,
        public string $email,
        public array $groups,
        public bool $selfRegistered,
        public bool $privileged,
        public bool $administrator,
        public bool $emergency,
        public bool $locked,
        public ?DateTimeInterface $codeSince,
        public ?DateTimeInterface $addressChangedAt,
        public DateTimeInterface $createdAt,
        public ?DateTimeInterface $dutySince = null,
        public ?DateTimeInterface $privilegedSince = null,
        public ?DateTimeInterface $unlockedAt = null,
    ) {}

    public function hasCode(): bool
    {
        return $this->codeSince !== null;
    }

    /** Gehört das Konto ausschliesslich einer lernenden Person? Dann gilt {@see StudentPasskeys} (§3e). */
    public function onlyStudent(): bool
    {
        return ! $this->emergency && $this->groups !== [] && array_diff($this->groups, [self::STUDENT]) === [];
    }

    /** Fällt das Konto unter die Pflicht (PP1, PP9)? Ohne Personengruppe ja, ausser es hat sich selbst registriert. */
    public function underDuty(): bool
    {
        if ($this->emergency) {
            return false;
        }

        return $this->groups === [] ? ! $this->selfRegistered : array_diff($this->groups, [self::STUDENT]) !== [];
    }
}
