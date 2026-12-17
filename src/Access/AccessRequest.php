<?php

namespace EduKSX\Core\Access;

/**
 * Eine Zugriffsfrage an die einheitliche Prüfung (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung», #148):
 * welches Recht, in welcher Organisation, auf welchem Objekt, durch welche Art von Akteur.
 *
 * `$scopes` ist die «Quelle der Geltungsbereiche»: Das Modul nennt **alle** Geltungsbereiche, in denen das Objekt
 * liegt, je Typ die IDs – auch die umschliessenden (eine Klasse liegt in ihrem Standort und ihrer Stufe, E34):
 *
 *     new AccessRequest('pupils.read', $organizationId, ['class' => ['class-3a'], 'site' => ['site-nord'], 'level' => ['cycle-3']]);
 *
 * Die Organisation selbst muss nicht genannt werden. Fehlt ein Typ, den eine Zuweisung verlangt, gilt dieser Weg als
 * nicht auflösbar und wird verweigert (R34). Ein Geltungsbereich schränkt nur ein und erweitert nie (R21). Ob der zweite
 * Faktor frisch bestätigt ist (Step-up), nennt nicht das Modul: Das liest {@see AccessCheck} aus dem geprüften Token.
 *
 * @experimental
 */
final readonly class AccessRequest
{
    /**
     * @param  string  $ability  Recht aus dem Manifest, z. B. `pupils.read`
     * @param  string  $organizationId  Zielorganisation der laufenden Anfrage
     * @param  array<string, list<string>>  $scopes  Geltungsbereiche des Objekts: Typ → IDs
     * @param  string  $actor  Art des Akteurs: `person`, `guest` oder `service`
     */
    public function __construct(
        public string $ability,
        public string $organizationId,
        public array $scopes = [],
        public string $actor = 'person',
    ) {}
}
