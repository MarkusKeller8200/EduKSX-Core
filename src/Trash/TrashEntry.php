<?php

namespace EduKSX\Core\Trash;

/**
 * Eintrag der Liste «Papierkorb» (#657).
 *
 * @experimental
 */
final readonly class TrashEntry
{
    /**
     * @param  string  $deletedAt  Zeitpunkt des Löschens, UTC
     * @param  string|null  $deletedById  Konto, das gelöscht hat; der Name kommt aus dem Modul
     * @param  string  $purgeAt  ab diesem Zeitpunkt (UTC) löscht der nächste Löschlauf endgültig, ausser eine Sperre hält ihn auf
     * @param  bool  $restricted  eingeschränkte Bearbeitung (B13): lässt sich nicht wiederherstellen, bis sie aufgehoben ist
     */
    public function __construct(
        public string $kind,
        public string $kindLabel,
        public string $id,
        public string $title,
        public string $deletedAt,
        public ?string $deletedById,
        public string $purgeAt,
        public bool $restricted = false,
    ) {}

    /** @internal */
    public function restrict(): self
    {
        return new self($this->kind, $this->kindLabel, $this->id, $this->title, $this->deletedAt, $this->deletedById, $this->purgeAt, true);
    }

    /** @return array{kind: string, kind_label: string, id: string, title: string, deleted_at: string, deleted_by_id: string|null, purge_at: string, restricted: bool} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'kind_label' => $this->kindLabel, 'id' => $this->id, 'title' => $this->title, 'deleted_at' => $this->deletedAt, 'deleted_by_id' => $this->deletedById, 'purge_at' => $this->purgeAt, 'restricted' => $this->restricted];
    }
}
