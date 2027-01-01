<?php

namespace EduKSX\Core\Disclosure;

use Closure;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use stdClass;

/**
 * Ein Abschnitt der Auskunft «alle Daten einer Person» (DB-Standard B8, #658): eine Tabelle, ihre Felder und die Spalte mit dem Konto.
 *
 *     PersonalData::register(new DisclosureSection('orders', 'Bestellungen', 'orders', person: ['user_id'],
 *         fields: ['status', 'ordered_at', 'approved_by_id'],
 *         administrationOnly: ['handling_note'],
 *         omitted: ['import_key' => 'nur technisch'],
 *     ));
 *
 * Ausgegeben wird nur, was hier steht. Jede andere Spalte der Tabelle steht in `omitted` (mit Grund, in der Auskunft genannt) oder
 * `concealed`, sonst meldet sie der Konformitätstest. Ohne Angabe bleiben dürfen `id`, `lock_version` und geheime Spalten; diese gibt die
 * Auskunft nie aus, auch wenn sie in `fields` stehen.
 *
 * Verweise auf ein anderes Konto ersetzt der Core durch «andere Person»: Spalten wie `user_id`, `actor_id` oder `…_by_id` von selbst,
 * weitere nennt `others`. Texte und JSON-Felder prüft er nicht; nennen sie andere Personen, gehören sie in `omitted` oder werden in `map` bereinigt.
 *
 * @experimental
 */
final readonly class DisclosureSection
{
    /**
     * @param  string  $key  eindeutig, z. B. `orders`
     * @param  string  $label  deutsche Bezeichnung
     * @param  list<string>  $person  Spalten mit dem Konto; eine davon genügt
     * @param  list<string>  $fields  Felder beider Fassungen
     * @param  list<string>  $personOnly  Felder, die nur die Person selbst sieht
     * @param  list<string>  $administrationOnly  Felder, die nur die Administration sieht
     * @param  array<string, string>  $omitted  Spalte → Grund; die Auskunft nennt Feld und Grund
     * @param  array<string, string>  $concealed  Spalte → Grund; die Auskunft nennt sie nicht, weil schon der Hinweis etwas über andere verriete. Der Grund steht nur im Code.
     * @param  list<string>  $others  weitere Spalten mit einem Verweis auf ein Konto
     * @param  array<string, string>  $names  Spalte mit dem Namen einer Person → Spalte mit ihrem Verweis; wird mit ihm ersetzt
     * @param  list<string>  $checked  geprüft: nennt keine andere Person. Nötig für Felder auf `_id`, Namen und JSON-Felder, die weder `others`, `names` noch `map` behandelt
     * @param  array<string, string>  $terms  Feld → deutsche Bezeichnung; sonst gilt `Data\Descriptions`
     * @param  string|null  $purpose  Zweck; sonst gilt `Data\Purposes`, zuletzt die Beschreibung der Tabelle
     * @param  bool  $platform  nur Sache des Plattformbetriebs: fehlt in der Fassung für die Administration einer Organisation und wird dort genannt
     * @param  bool  $accountWide  Die Tabelle nennt keine Organisation und gehört zum Konto selbst; ohne diese Angabe fehlt sie in der Fassung für die Administration, weil sie Zeilen anderer Organisationen enthalten kann
     * @param  (Closure(Builder, DisclosureSubject): mixed)|null  $select  eigene Auswahl statt `person`; die Organisation schränkt der Core ein
     * @param  (Closure(array<string, mixed>, DisclosureSubject): array<string, mixed>)|null  $map  eine Zeile aufbereiten, z. B. entschlüsseln; danach bleiben nur die erlaubten Felder
     * @param  (Closure(stdClass, DisclosureSubject): bool)|null  $withheld  Ist die Zeile durch eine Sperre zum Schutz einer anderen Person gedeckt (B2b AS2, AS4)? Die Person erfährt davon nichts.
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $table,
        public array $person = [],
        public array $fields = [],
        public array $personOnly = [],
        public array $administrationOnly = [],
        public array $omitted = [],
        public array $concealed = [],
        public array $others = [],
        public array $names = [],
        public array $checked = [],
        public array $terms = [],
        public ?string $purpose = null,
        public bool $platform = false,
        public bool $accountWide = false,
        public ?Closure $select = null,
        public ?Closure $map = null,
        public ?Closure $withheld = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{1,62}$/D', $key) !== 1 || trim($label) === '') {
            throw new InvalidArgumentException('Auskunft: Ein Abschnitt braucht einen Schlüssel aus Kleinbuchstaben, Ziffern und _ und eine Bezeichnung.');
        }
        if ($person === [] && $select === null) {
            throw new InvalidArgumentException("Auskunft: «{$key}» nennt weder die Spalte mit dem Konto noch eine eigene Auswahl.");
        }
        $named = [...$fields, ...$personOnly, ...$administrationOnly, ...array_keys($omitted), ...array_keys($concealed)];
        if (count($named) !== count(array_unique($named))) {
            throw new InvalidArgumentException("Auskunft: «{$key}» nennt ein Feld mehrfach.");
        }
        foreach ([...$omitted, ...$concealed] as $column => $reason) {
            if (trim($reason) === '') {
                throw new InvalidArgumentException("Auskunft: «{$key}.{$column}» fehlt ohne Grund.");
            }
        }
    }

    /** @return list<string> Felder dieser Fassung */
    public function visible(bool $administration): array
    {
        return [...$this->fields, ...($administration ? $this->administrationOnly : $this->personOnly)];
    }

    /** @return array<string, string> was in dieser Fassung fehlt, mit Grund */
    public function missing(bool $administration): array
    {
        return [
            ...array_fill_keys($administration ? $this->personOnly : $this->administrationOnly, $administration ? 'sieht nur die Person selbst' : 'nur in der Auskunft durch die Administration'),
            ...$this->omitted,
        ];
    }

    /** @return list<string> Spalten, zu denen der Abschnitt etwas sagt */
    public function considered(): array
    {
        return [...$this->person, ...$this->fields, ...$this->personOnly, ...$this->administrationOnly, ...array_keys($this->omitted), ...array_keys($this->concealed)];
    }

    /** Verweist die Spalte auf ein Konto? */
    public function isReference(string $column): bool
    {
        return in_array($column, $this->person, true) || in_array($column, $this->others, true) || preg_match(PersonalData::REFERENCE, $column) === 1;
    }
}
