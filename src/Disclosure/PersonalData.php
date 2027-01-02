<?php

namespace EduKSX\Core\Disclosure;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataClass;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Data\Purposes;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Module;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Auskunft «alle Daten einer Person» (DB-Standard B8 und B2b AS1 bis AS6, #658): ein Format für alle Module. Der Core liefert die Angaben
 * aus seinen eigenen Tabellen, das Modul meldet seine Abschnitte in `boot()` an:
 *
 *     PersonalData::register(new DisclosureSection('accounts', 'Konto', 'users', person: ['id'], fields: ['name', 'email', 'created_at'], …));
 *     PersonalData::exempt('imports', 'nur Dateinamen, ohne Bezug zu einem Konto');
 *     PersonalData::authorizeUsing(fn (Authenticatable $by, string $organizationId, string $account): bool => …);
 *
 *     return PersonalData::response(PersonalData::forPerson($request->user()));                                    // «Meine Daten»
 *     $auskunft = PersonalData::forAdministration($organizationId, $konto, $request->user(), 'AUS-2027-0007');      // Gesuch per Brief
 *
 * - **Nur gemeldete Felder** erscheinen. Der Konformitätstest (`assertPersonalDataComplete()`) meldet Tabellen mit Personenbezug, zu denen
 *   nichts gemeldet ist, und Spalten, über die ein Abschnitt nichts sagt.
 * - **Geheimes** erscheint nie, andere Personen sind ersetzt ({@see DisclosureSection}).
 * - **Sperren zum Schutz einer anderen Person** (B2b) erwähnt die Auskunft nie. Jede trägt denselben Hinweis, ob etwas fehlt oder nicht.
 * - **Protokoll:** Jede Ausgabe steht als `personal_data.disclosed` im Sicherheitsprotokoll, ohne Inhalt. Ohne Protokoll gibt es keine Auskunft.
 * - **Organisation:** Die Administration erhält nur Zeilen ihrer Organisation, dazu die Angaben zum Konto selbst aus Tabellen ohne
 *   Organisation. Was der Plattformbetrieb führt, nennt die Auskunft unter `not_included`.
 *
 * - **Frische Bestätigung:** Die Datei enthält alles auf einmal. Die Route gehört hinter das Step-up der Anmeldung.
 *
 * Nicht dabei: die Suche nach Namen in Texten und die Auskunft über ein Kind auf Gesuch eines Elternteils; das bleibt im Modul.
 *
 * @experimental
 */
final class PersonalData
{
    public const FORMAT = 'eduksx.personal-data/1';

    public const ACTION = 'personal_data.disclosed';

    public const OTHER = 'andere Person';

    /** Höchstens so viele Zeilen je Abschnitt; darüber steht `complete` auf false. */
    public const MAX_ROWS = 10000;

    /** B2b AS3: in jeder Auskunft gleich, unabhängig davon, ob etwas zurückgehalten wurde. */
    public const NOTICE = 'Diese Auskunft enthält keine Angaben über andere Personen, deren Bekanntgabe eingeschränkt sein kann. Über eine weitergehende Auskunft entscheidet die zuständige Stelle auf Gesuch.';

    /** B2b AS4: in jeder Auskunft durch die Administration. */
    public const REVIEW = 'Vor der Herausgabe: Prüfung durch die Stelle mit dem Recht, Sperrvermerke zu lesen.';

    /** Spalten, die auf ein Konto verweisen. */
    public const REFERENCE = '/(^|(?<!service)_)(account|user|actor|author|person)_id$|_by(_id)?$/D';

    /** Spalten, über die ein Abschnitt nichts sagen muss. */
    private const TECHNICAL = ['id', 'lock_version'];

    /** @var array<string, DisclosureSection> */
    private static array $sections = [];

    /** @var array<string, array{reason: string, named: bool}> */
    private static array $exempt = [];

    /**
     * Schritte, die verraten, dass es ein anderes Konto zur selben Person gibt (VK4 d); in der Auskunft heissen sie gleich.
     */
    private const NEUTRAL = ['identity.redirect_released', 'identity.redirect_agreed', 'identity.redirect_confirmed'];

    /** Freigabe durch eine zweite Person (#681): Sie kann auf zurückgehaltene Angaben hinweisen und fehlt darum in der Auskunft (AS2). */
    private const RELEASED = 'personal_data.released';

    /** @var list<string> */
    private static array $silent = [];

    /** @var (Closure(Authenticatable, string, string): bool)|null */
    private static ?Closure $authorize = null;

    /** @var (Closure(Authenticatable, string, string): bool)|null */
    private static ?Closure $withheld = null;

    /** Abschnitt anmelden; derselbe Schlüssel ersetzt einen früheren, auch einen des Core. */
    public static function register(DisclosureSection $section): void
    {
        self::$sections[$section->key] = $section;
    }

    /**
     * Tabelle mit Personenbezug begründet weglassen. Die Auskunft nennt sie mit dem Grund, mit `$named` false nicht: wenn schon der
     * Hinweis etwas über andere verriete.
     */
    public static function exempt(string $table, string $reason, bool $named = true): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException("Auskunft: «{$table}» fehlt ohne Grund.");
        }
        self::$exempt[$table] = ['reason' => $reason, 'named' => $named];
    }

    /**
     * Wer eine Auskunft über ein Konto erstellen darf: Recht für die ganze Organisation **und** das Konto gehört zu ihr. Ohne diese
     * Angabe gibt es keine Fassung für die Administration.
     *
     * @param  (Closure(Authenticatable $by, string $organizationId, string $account): bool)|null  $allowed
     */
    public static function authorizeUsing(?Closure $allowed): void
    {
        self::$authorize = $allowed;
    }

    /**
     * Wer den zurückgehaltenen Teil sieht: das Recht `read_protected` für Sperrvermerke (B2b AS4). Ohne diese Angabe sieht ihn niemand.
     *
     * @param  (Closure(Authenticatable $by, string $organizationId, string $account): bool)|null  $allowed
     */
    public static function withheldUsing(?Closure $allowed): void
    {
        self::$withheld = $allowed;
    }

    /**
     * Schritte im Sicherheitsprotokoll, die eine andere Person vor der anfragenden schützen (B2b AS2), z. B. ein Sperrvermerk mit ihr als
     * Ziel. Sie fehlen in der Auskunft ohne Hinweis; den zurückgehaltenen Teil sieht nur, wer das Recht dazu hat.
     *
     * @param  list<string>  $actions  ganze Namen, z. B. `pupils.protection_set`
     */
    public static function withholdEvents(array $actions): void
    {
        self::$silent = array_values(array_unique([...self::$silent, ...$actions]));
    }

    /** Nur für Tests. */
    public static function reset(): void
    {
        self::$sections = [];
        self::$exempt = [];
        self::$silent = [];
        self::$authorize = null;
        self::$withheld = null;
    }

    /** @return array<string, DisclosureSection> Abschnitte des Core und des Moduls */
    public static function sections(): array
    {
        return [...CoreSections::all(), ...self::$sections];
    }

    /**
     * Auskunft für die angemeldete Person über ihr eigenes Konto.
     *
     * @param  list<string>  $organizations  Organisationen der Person; nötig, wenn Tabellen mit `RowSecurity` getrennt sind
     * @return array<string, mixed>
     *
     * @throws LogicException ohne Sicherheitsprotokoll oder wenn die Trennung der Datenbank Zeilen ausblenden würde
     */
    public static function forPerson(Authenticatable $person, array $organizations = []): array
    {
        $account = self::idOf($person);
        $who = IdentAccounts::of($account);
        $subject = new DisclosureSubject($account, $who['subjects'], ambiguous: $who['ambiguous']);

        return self::disclose($subject, $organizations, false, $who['linked'] === false, $person, null, IdentityLinks::unclearAnywhere($account));
    }

    /**
     * Auskunft durch die Administration einer Organisation auf ein Gesuch.
     *
     * @param  string  $account  Kennung des Kontos im Modul
     * @param  string  $case  Geschäftsnummer des Gesuchs, nie ein Name
     * @return array<string, mixed>
     *
     * @throws AuthorizationException ohne das Recht; der Versuch steht im Protokoll
     * @throws InvalidArgumentException bei ungültiger Geschäftsnummer, Organisation oder Kennung
     */
    public static function forAdministration(string $organizationId, string $account, Authenticatable $by, string $case): array
    {
        $purpose = new AuditPurpose(AuditPurpose::SUBJECT_ACCESS, $case);
        if (! self::assessed()) {
            throw new LogicException('Auskunft: gesperrt, bis das Modul mit eduksx.disclosure.assessed_on das Datum der nachgeführten Folgenabschätzung nennt.');
        }
        if (! Str::isUuid($organizationId) || $account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            throw new InvalidArgumentException('Auskunft: Organisation und Konto brauchen ihre interne Kennung, nie einen Namen oder eine Adresse.');
        }
        self::assertLog();
        $organizationId = strtolower($organizationId);
        $account = Str::isUuid($account) ? strtolower($account) : $account;
        $allowed = self::$authorize ?? throw new LogicException('Auskunft: PersonalData::authorizeUsing() fehlt im Modul.');
        $who = IdentAccounts::of($account);
        $subject = new DisclosureSubject($who['account'], [...$who['subjects'], $account], true, $organizationId, $who['ambiguous']);
        // nie über sich selbst: Der zurückgehaltene Teil schützt andere gerade vor dieser Person (AS2); dafür ist forPerson() da
        if ($subject->is(self::idOf($by)) || $allowed($by, $organizationId, $account) !== true) {
            SecurityLog::step(self::ACTION, ['type' => 'account', 'id' => $account], 'denied', $organizationId, [...self::by($by), ...$purpose->details(), 'version' => 'administration'], null, self::actor($by));
            throw new AuthorizationException('Für diese Auskunft fehlt das Recht.');
        }
        $withheld = self::$withheld !== null && (self::$withheld)($by, $organizationId, $account) === true;

        return self::disclose($subject, [$organizationId], $withheld, $who['linked'] === false, $by, $purpose);
    }

    /**
     * Nennt das Modul das Datum seiner nachgeführten Folgenabschätzung (KONZEPT-ADMINSEITEN E4-5)? Ein Datum in der Zukunft gilt nicht.
     */
    public static function assessed(): bool
    {
        $date = config('eduksx.disclosure.assessed_on');

        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && $date <= CarbonImmutable::now('Europe/Zurich')->toDateString();
    }

    /**
     * Darf diese Person die Auskunft über das Konto erstellen oder freigeben? Nie über sich selbst. Ohne Eintrag im Protokoll.
     *
     * @internal
     */
    public static function mayDisclose(string $organizationId, string $account, Authenticatable $by): bool
    {
        $who = IdentAccounts::of($account);

        return self::$authorize !== null && ! (new DisclosureSubject($who['account'], [...$who['subjects'], $account]))->is(self::idOf($by)) && (self::$authorize)($by, $organizationId, $account) === true;
    }

    /** @internal Sieht diese Person den zurückgehaltenen Teil? */
    public static function seesWithheld(string $organizationId, string $account, Authenticatable $by): bool
    {
        return self::$withheld !== null && (self::$withheld)($by, $organizationId, $account) === true;
    }

    /**
     * Enthielte die Auskunft besonders schützenswerte oder zurückgehaltene Angaben (E4-3)? Ein Feld ohne Datenklasse zählt als
     * schützenswert. Was die Person nicht sähe, zählt nicht: Die Antwort verriete es sonst.
     *
     * @internal
     */
    public static function isSensitive(string $organizationId, string $account, Authenticatable $by, string $case): bool
    {
        $who = IdentAccounts::of($account);
        $subject = new DisclosureSubject($who['account'], [...$who['subjects'], $account], true, $organizationId, $who['ambiguous']);
        $tables = array_column(Schema::getTables(), 'name');
        $withheld = self::seesWithheld($organizationId, $account, $by);
        foreach (self::sections() as $section) {
            if ($section->platform || ! in_array($section->table, $tables, true) || (! $section->accountWide && ! Schema::hasColumn($section->table, 'organization_id'))) {
                continue;
            }
            [$open, $held] = self::rows($section, $subject, [$organizationId]);
            if ($held !== [] && $withheld) {
                return true;
            }
            foreach ($open as $row) {
                foreach ($row as $field => $value) {
                    if ($value !== null && (! DataClasses::has($section->table, $field) || DataClasses::of($section->table, $field) === DataClass::Sensitive)) {
                        return true;
                    }
                }
            }
        }

        // Schritte zum Schutz anderer im Sicherheitsprotokoll (AS2)
        return $withheld && self::$silent !== [] && self::events($subject, new AuditPurpose(AuditPurpose::SUBJECT_ACCESS, $case))[1] !== [];
    }

    /**
     * Auskunft als Datei, ohne Zwischenspeicher.
     *
     * @param  array<string, mixed>  $disclosure
     */
    public static function response(array $disclosure, string $name = 'auskunft'): JsonResponse
    {
        return new JsonResponse($disclosure, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'attachment; filename="'.(Str::slug($name) ?: 'auskunft').'-'.CarbonImmutable::now()->format('Y-m-d').'.json"',
            'X-Content-Type-Options' => 'nosniff',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Was der Auskunft fehlt (leer = vollständig).
     *
     * @param  list<string>  $tables  vorhandene Tabellen
     * @return list<string>
     */
    public static function problems(array $tables): array
    {
        $problems = [];
        $covered = [];
        foreach (self::sections() as $section) {
            if (! in_array($section->table, $tables, true)) {
                continue;
            }
            $covered[$section->table] = [...($covered[$section->table] ?? []), ...$section->considered()];
            $columns = Schema::getColumnListing($section->table);
            foreach ([...$section->visible(false), ...$section->administrationOnly] as $field) {
                if (! in_array($field, $columns, true) && $section->map === null) {
                    $problems[] = "Abschnitt «{$section->key}»: Die Spalte «{$section->table}.{$field}» gibt es nicht.";
                } elseif (in_array($field, $columns, true) && self::isSecret($section->table, $field)) {
                    $problems[] = "Abschnitt «{$section->key}»: «{$section->table}.{$field}» ist geheim und erscheint nie.";
                } elseif (self::term($section, $field) === null) {
                    $problems[] = "Abschnitt «{$section->key}»: «{$section->table}.{$field}» hat keine deutsche Bezeichnung (Descriptions::define).";
                }
            }
            foreach (self::unchecked($section) as $field) {
                $problems[] = "Abschnitt «{$section->key}»: «{$section->table}.{$field}» kann eine andere Person nennen (others, names, map oder checked).";
            }
            if (! $section->accountWide && ! $section->platform && ! in_array('organization_id', $columns, true)) {
                $problems[] = "Abschnitt «{$section->key}»: «{$section->table}» nennt keine Organisation; accountWide oder platform angeben.";
            }
            if (self::purpose($section) === null) {
                $problems[] = "Abschnitt «{$section->key}»: Der Zweck fehlt (Purposes::define).";
            }
        }
        $exempt = [...CoreSections::exempt(), ...self::$exempt];
        foreach ($tables as $table) {
            if (in_array($table, DataClasses::FRAMEWORK, true) || str_starts_with($table, 'sqlite_')) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            if (! isset($covered[$table])) {
                $personal = array_values(array_filter($columns, fn (string $column): bool => preg_match(self::REFERENCE, $column) === 1
                    || in_array(DataClasses::of($table, $column), [DataClass::Personal, DataClass::Sensitive], true)));
                if ($personal !== [] && ! isset($exempt[$table])) {
                    $problems[] = "Tabelle «{$table}» hat Personenbezug (".implode(', ', $personal).') und fehlt in der Auskunft: PersonalData::register() oder PersonalData::exempt().';
                }

                continue;
            }
            foreach (array_diff($columns, $covered[$table], self::TECHNICAL) as $column) {
                if (! self::isSecret($table, $column)) {
                    $problems[] = "Spalte «{$table}.{$column}»: Die Auskunft sagt nichts dazu (fields, omitted oder concealed).";
                }
            }
        }

        return $problems;
    }

    /**
     * Ausgegebene Felder, die eine andere Person nennen können, ohne dass der Abschnitt etwas dazu sagt.
     *
     * @return list<string>
     */
    private static function unchecked(DisclosureSection $section): array
    {
        if ($section->map !== null) {
            return [];
        }
        $out = [];
        foreach (Schema::getColumns($section->table) as $column) {
            $name = $column['name'];
            $handled = $name === 'organization_id' || in_array($name, $section->checked, true) || isset($section->names[$name]) || $section->isReference($name);
            if (! $handled && in_array($name, [...$section->visible(false), ...$section->administrationOnly], true)
                && (preg_match('/_ids?$/D', $name) === 1 || str_contains($column['type_name'], 'json')
                    || (preg_match('/(^|_)(name|label)$/D', $name) === 1 && DataClasses::of($section->table, $name) === DataClass::Personal))) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $organizations
     * @return array<string, mixed>
     */
    private static function disclose(DisclosureSubject $subject, array $organizations, bool $showWithheld, bool $unlinked, Authenticatable $by, ?AuditPurpose $purpose, bool $unclear = false): array
    {
        self::assertLog();
        $organizations = array_values(array_unique(array_map(strtolower(...), $organizations)));
        $tables = array_column(Schema::getTables(), 'name');
        $sections = [];
        $withheld = [];
        $elsewhere = [];
        $count = 0;
        foreach (self::sections() as $section) {
            if ($unclear || ! in_array($section->table, $tables, true)) {
                continue;
            }
            if ($section->platform && $subject->administration) {
                $elsewhere[] = ['label' => $section->label, 'reason' => 'führt der Plattformbetrieb und gibt er selbst heraus'];

                continue;
            }
            if ($subject->administration && ! $section->accountWide && ! Schema::hasColumn($section->table, 'organization_id')) {
                $elsewhere[] = ['label' => $section->label, 'reason' => 'lässt sich keiner Organisation zuordnen'];

                continue;
            }
            [$open, $held, $complete] = self::rows($section, $subject, $organizations);
            $sections[] = self::describe($section, $subject->administration, $open, $complete);
            $count += count($open);
            if ($held !== [] && $showWithheld) {
                $withheld[] = self::describe($section, true, $held, true);
            }
        }
        if (! $unclear) {
            [$events, $silent] = self::events($subject, $purpose);
            $sections[] = $events;
            $count += count($events['rows']);
            if ($silent !== [] && $showWithheld) {
                $withheld[] = [...$events, 'rows' => $silent];
            }
        }
        foreach ([...CoreSections::exempt(), ...self::$exempt] as $table => $exempt) {
            if ($exempt['named'] && in_array($table, $tables, true)) {
                $elsewhere[] = ['label' => Descriptions::table($table)[0] ?? $table, 'reason' => $exempt['reason']];
            }
        }
        if ($subject->administration) {
            $elsewhere[] = ['label' => 'Angaben und Einträge im Sicherheitsprotokoll ohne Organisation', 'reason' => 'führt der Plattformbetrieb und gibt er selbst heraus'];
        }
        $version = $subject->administration ? 'administration' : 'person';
        // Anzahl nur des offenen Teils: Ein zurückgehaltener Eintrag verriete sich sonst im Protokoll
        SecurityLog::step(self::ACTION, ['type' => 'account', 'id' => $subject->account], 'ok', $subject->organizationId,
            [...self::by($by), ...($purpose?->details() ?? []), 'version' => $version, 'sections' => count($sections), 'entries' => $count, ...($showWithheld ? ['protected' => true] : [])], null, self::actor($by));

        return [
            'format' => self::FORMAT,
            'version' => $version,
            'module' => Module::key(),
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'account' => $subject->account,
            'organization_id' => $subject->organizationId,
            ...($subject->administration ? [] : ['organizations' => $organizations === [] ? null : $organizations]),   // geprüft; null: alle
            'notice' => self::NOTICE,
            ...($subject->administration ? ['review' => self::REVIEW] : []),
            'hints' => [
                ...($unclear ? ['Zurzeit ist offen, wem dieses Konto gehört. Bis das geklärt ist, gibt die Kontoverwaltung Auskunft.'] : []),
                ...($unlinked ? ['Zu diesem Konto besteht keine Verknüpfung mit EduKSX-Ident. Angaben unter einer früheren Kennung können fehlen.'] : []),
                ...($subject->ambiguous ? ['Das Konto war oder ist mit mehreren Identitäten verknüpft. Handlungen aus dieser Zeit lassen sich nicht eindeutig einer Person zuordnen; Angaben zu den Identitäten fehlen darum.'] : []),
            ],
            'sections' => $sections,
            'not_included' => $elsewhere,
            ...($showWithheld ? ['withheld' => $withheld] : []),
        ];
    }

    /**
     * @param  list<string>  $organizations
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: bool} offene Zeilen, zurückgehaltene Zeilen, vollständig
     */
    private static function rows(DisclosureSection $section, DisclosureSubject $subject, array $organizations): array
    {
        $types = array_column(Schema::getColumns($section->table), 'type_name', 'name');
        $fields = array_values(array_filter($section->visible($subject->administration), fn (string $field): bool => ! self::isSecret($section->table, $field)));
        if ($fields === []) {
            return [[], [], true];
        }
        $separated = isset($types['organization_id']);
        $read = function (?string $organizationId) use ($section, $subject, $types, $fields, $separated): array {
            $who = $subject->within($organizationId);
            $query = DB::table($section->table);
            if ($separated && $organizationId !== null) {
                $query->where('organization_id', $organizationId);
            }
            if ($section->select !== null) {
                $query->where(fn (Builder $q): mixed => ($section->select)($q, $who));
            } else {
                $query->where(fn (Builder $q) => self::owned($q, $section, $who, $types));
            }
            $open = $held = [];
            $complete = true;
            foreach ($query->orderBy(isset($types['id']) ? 'id' : (string) ($section->person[0] ?? array_key_first($types)))->cursor() as $row) {
                $protected = $section->withheld !== null && ($section->withheld)($row, $who);
                if (! $protected && count($open) >= self::MAX_ROWS) {
                    $complete = false;
                    break;
                }
                $values = self::values($section, $row, $who, $fields);
                $protected ? $held[] = $values : $open[] = $values;
            }

            return [$open, $held, $complete];
        };
        if ($subject->organizationId !== null) {
            return $separated ? RowSecurity::run($subject->organizationId, fn (): array => $read($subject->organizationId)) : $read($subject->organizationId);
        }
        if (! $separated || ! RowSecurity::supported() || RowSecurity::problems($section->table) !== []) {
            return RowSecurity::unfiltered(fn (): array => $read(null));   // bricht ab, statt Zeilen still auszublenden
        }
        if ($organizations === []) {
            throw new LogicException("Auskunft: «{$section->table}» ist nach Organisationen getrennt; forPerson() braucht die Organisationen der Person.");
        }
        $all = [[], [], true];
        foreach ($organizations as $organizationId) {
            [$open, $held, $complete] = RowSecurity::run($organizationId, fn (): array => $read($organizationId));
            $all = [[...$all[0], ...$open], [...$all[1], ...$held], $all[2] && $complete];
        }

        return $all;
    }

    /** @param  array<string, string>  $types */
    private static function owned(Builder $query, DisclosureSection $section, DisclosureSubject $subject, array $types): void
    {
        $matched = false;
        foreach ($section->person as $column) {
            $type = $types[$column] ?? '';
            // PostgreSQL bricht ab, wenn die Kennung nicht zum Typ der Spalte passt
            $ids = array_values(array_filter($subject->ids(), fn (string $id): bool => match (true) {
                $type === 'uuid' => Str::isUuid($id),
                str_starts_with($type, 'int') || str_contains($type, 'serial') => ctype_digit($id),
                default => true,
            }));
            if ($ids !== []) {
                $query->orWhereIn($column, $ids);
                $matched = true;
            }
        }
        if (! $matched) {
            $query->whereRaw('1 = 0');
        }
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function values(DisclosureSection $section, stdClass $row, DisclosureSubject $subject, array $fields): array
    {
        $raw = (array) $row;
        $values = $section->map !== null ? ($section->map)($raw, $subject) : $raw;
        $out = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            $reference = $section->names[$field] ?? ($section->isReference($field) ? $field : null);
            if ($value !== null && $reference !== null && ! $subject->is($raw[$reference] ?? null) && $value !== 'system') {
                $value = self::OTHER;
            } elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?(\+00(:?00)?)?$/D', $value) === 1) {
                $value = str_replace(' ', 'T', substr($value, 0, 19)).'Z';
            } elseif (is_string($value) && preg_match('/^[\[{]/', $value) === 1) {
                $value = json_decode($value, true) ?? $value;
            }
            $out[$field] = $value;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private static function describe(DisclosureSection $section, bool $administration, array $rows, bool $complete): array
    {
        $fields = [];
        foreach ($section->visible($administration) as $field) {
            if (! self::isSecret($section->table, $field)) {
                $fields[$field] = self::term($section, $field) ?? $field;
            }
        }
        $omitted = [];
        foreach ($section->missing($administration) as $field => $reason) {
            $omitted[] = ['field' => $field, 'label' => self::term($section, $field) ?? $field, 'reason' => $reason];
        }

        return [
            'key' => $section->key, 'label' => $section->label, 'purpose' => self::purpose($section),
            'fields' => $fields, 'rows' => $rows, 'omitted' => $omitted, 'complete' => $complete,
        ];
    }

    /**
     * Sicherheitsprotokoll in der Form der Auskunft aus dem Protokoll: ohne Gegenseite, Begründung und Angaben.
     *
     * @return array{0: array{key: string, label: string, purpose: string|null, fields: array<string, string>, rows: list<array<string, mixed>>, omitted: list<array{field: string, label: string, reason: string}>, complete: bool}, 1: list<array<string, mixed>>} Abschnitt und zurückgehaltene Einträge
     */
    private static function events(DisclosureSubject $subject, ?AuditPurpose $purpose): array
    {
        $result = $subject->organizationId !== null && $purpose !== null
            ? SecurityLogReader::subject($subject->organizationId, $purpose, $subject->account, $subject->subjects)
            : SecurityLogReader::own($subject->account, $subject->subjects);
        $table = SecurityLog::table();
        $key = Purposes::of($table);
        $open = $silent = [];
        foreach ($result['entries'] as $entry) {
            if ($entry['action'] === self::RELEASED && $entry['role'] !== 'actor') {
                continue;   // `omitted` nennt es immer gleich
            }
            if (in_array($entry['action'], self::$silent, true)) {
                $silent[] = $entry;
            } else {
                $open[] = in_array($entry['action'], self::NEUTRAL, true) ? [...$entry, 'action' => 'identity.request_decided'] : $entry;
            }
        }

        return [[
            'key' => 'security_events', 'label' => 'Sicherheitsprotokoll',
            'purpose' => $key !== null ? Purposes::map()[$key]['purpose'] : 'Anmeldungen, Rechte und heikle Schritte nachvollziehen',
            'fields' => [
                'occurred_at' => 'Zeitpunkt', 'action' => 'Aktion', 'role' => 'Beteiligung (actor: selbst gehandelt, target und subject: betroffen)', 'result' => 'Ergebnis',
                'repeated' => 'Wiederholungen', 'window_from' => 'Erste Wiederholung', 'last_at' => 'Letzte Wiederholung',
            ],
            'rows' => $open,
            'omitted' => [
                ['field' => 'details', 'label' => 'Angaben, Begründung und Gegenseite', 'reason' => 'können andere Personen nennen'],
                ['field' => 'action', 'label' => 'Freigaben einer Auskunft durch eine zweite Person', 'reason' => 'gehören zur Prüfung des Gesuchs'],
                ['field' => 'hash', 'label' => 'Prüfwerte', 'reason' => 'nur technisch'],
                ['field' => 'organization_id', 'label' => 'Einträge gelöschter Organisationen', 'reason' => 'Ihr Protokoll ist geschlossen'],
            ],
            'complete' => $result['complete'],
        ], $silent];
    }

    private static function term(DisclosureSection $section, string $field): ?string
    {
        return $section->terms[$field] ?? Descriptions::column($section->table, $field)['term'] ?? null;
    }

    private static function purpose(DisclosureSection $section): ?string
    {
        $key = Purposes::of($section->table);

        return $section->purpose ?? ($key !== null ? Purposes::map()[$key]['purpose'] : Descriptions::table($section->table)[0] ?? null);
    }

    private static function isSecret(string $table, string $column): bool
    {
        return DataClasses::of($table, $column) === DataClass::Secret;
    }

    private static function assertLog(): void
    {
        if (! SecurityLog::installed()) {
            throw new LogicException('Auskunft: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Eintrag gibt es keine Auskunft.');
        }
    }

    private static function idOf(Authenticatable $account): string
    {
        $id = $account->getAuthIdentifier();
        $id = is_int($id) || is_string($id) ? (string) $id : '';
        if ($id === '') {
            throw new InvalidArgumentException('Auskunft: Das Konto hat keine Kennung.');
        }

        return Str::isUuid($id) ? strtolower($id) : $id;
    }

    private static function actor(Authenticatable $by): Actor
    {
        $id = self::idOf($by);

        return new Actor('user', Str::isUuid($id) ? $id : null);
    }

    /** @return array<string, string> */
    private static function by(Authenticatable $by): array
    {
        $id = self::idOf($by);

        return Str::isUuid($id) ? [] : ['by' => $id];
    }
}
