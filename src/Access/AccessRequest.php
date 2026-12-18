<?php

namespace EduKSX\Core\Access;

/**
 * Eine Zugriffsfrage an die einheitliche Prüfung (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung», #148):
 * welches Recht, in welcher Organisation, auf welchem Objekt.
 *
 * `$scopes` ist die «Quelle der Geltungsbereiche»: Das Modul nennt **alle** Geltungsbereiche, in denen das Objekt
 * liegt, je Typ die IDs – auch die umschliessenden (eine Klasse liegt in ihrem Standort und ihrer Stufe, E34):
 *
 *     new AccessRequest('pupils.read', $organizationId, ['class' => ['class-3a'], 'site' => ['site-nord'], 'level' => ['cycle-3']]);
 *
 * Die Organisation selbst muss nicht genannt werden. Fehlt ein Typ, den eine Zuweisung verlangt, gilt dieser Weg als
 * nicht auflösbar und wird verweigert (R34). Ein Geltungsbereich schränkt nur ein und erweitert nie (R21). Die Art des
 * Akteurs (E60) und ob der zweite Faktor frisch bestätigt ist (Step-up), nennt nicht das Modul: Beides liest
 * {@see AccessCheck} aus dem geprüften Token.
 *
 * `$records` nennt die stabilen Referenzen der betroffenen Datensätze (DB-Standard B11) als UUID oder ULID, keine
 * Namen und keine Feldinhalte. Für ein Recht mit erhöhtem Schutz (`elevated`, E77 k) ist die Angabe Pflicht: Sie steht im
 * Sicherheitsprotokoll; fehlt sie, wird verweigert. Bei anderen Rechten bleibt sie unbeachtet.
 *
 * @experimental
 */
final readonly class AccessRequest
{
    /**
     * @param  string  $ability  Recht aus dem Manifest, z. B. `pupils.read`
     * @param  string  $organizationId  Zielorganisation der laufenden Anfrage
     * @param  array<string, list<string>>  $scopes  Geltungsbereiche des Objekts: Typ → IDs
     * @param  list<string>  $records  Stabile Referenzen der betroffenen Datensätze (E77 k)
     */
    public function __construct(
        public string $ability,
        public string $organizationId,
        public array $scopes = [],
        public array $records = [],
    ) {}
}
