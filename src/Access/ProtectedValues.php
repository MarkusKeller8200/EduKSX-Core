<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

/**
 * Einen geschützten Wert gezielt anzeigen (EduKSX-Architektur KONZEPT-ROLLEN §5 GW1–GW6, KONZEPT-PROTOKOLLIERUNG §3a; #556).
 *
 *     // config/eduksx.php: welche Felder zu welchem Leserecht gehören, bei besonders schützenswerten Feldern die Zwecke
 *     'protected_values' => [
 *         'pupils.read_protected' => ['fields' => ['ahv_number']],
 *         'pupils.read_sensitive' => ['fields' => ['diagnosis'], 'purposes' => ['support_planning', 'emergency_care']],
 *     ],
 *
 *     // Ansicht: «geschützt», mit oder ohne Knopf; nie, ob ein Wert vorhanden ist
 *     $feld = ProtectedValues::describe($claim, 'pupils.read_protected', 'ahv_number', $schuelerId, $bereiche);
 *     // Route POST ohne Kennung im Pfad: der Wert, einzeln und nach dem Klick
 *     return ProtectedValues::respond($request, $claim, 'pupils.read_protected', 'ahv_number', $schuelerId, $bereiche, fn () => $schueler->ahv_number);
 *
 * - **Recht (GW1):** nur `<ressource>.read_protected` oder `<ressource>.read_sensitive`, geprüft mit {@see AccessCheck}. Besonders
 *   schützenswerte Felder verlangen immer einen frischen zweiten Faktor (höchstens 15 Minuten), auch ohne `step_up` im Manifest. Ist die
 *   Bearbeitung des Datensatzes eingeschränkt, wird nichts angezeigt (DB-Standard B13 EB1); Sperrvermerke prüft das Modul vorher.
 * - **Zweck (GW3):** bei erhöhtem Schutz keiner; bei besonders schützenswerten Feldern ein Wert aus der festen Liste des Moduls, aus dem
 *   Vorgang gesetzt oder gewählt, nie Freitext.
 * - **Protokoll (GW5):** genau ein Eintrag je Anzeige, geschrieben **bevor** `$value` aufgerufen wird: `access.decision.allowed` (12 Monate)
 *   bzw. `access.decision.sensitive` (5 Jahre) mit Recht, Datensatz, Feld und Zweck, nie mit dem Wert und nie, ob er leer ist. Ohne
 *   Protokoll kein Wert. Die Kopie im Anwendungsprotokoll nennt nur Zeitpunkt, Art und Anzahl.
 * - **Anzeige (GW4):** Antwort mit `no-store`, nur auf eine schreibende Methode (POST), ohne Kennung in der Adresse. So steht sie auch in
 *   keinem Zugriffsprotokoll und in keinem Trace. Verdecken beim Verlassen der Seite übernimmt der Baustein von `@eduksx/ui`.
 *
 * @experimental
 */
final class ProtectedValues
{
    /** Ist der Zweck bei einem besonders schützenswerten Feld nicht genannt oder nicht in der Liste, steht dieser Grund im Protokoll. */
    public const PURPOSE_MISSING = 'purpose_missing';

    /** Die Bearbeitung des Datensatzes ist eingeschränkt. */
    public const RESTRICTED = 'processing_restricted';

    private const CODE = '/^[a-z][a-z0-9_]{0,59}$/D';

    private const RIGHT = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*\.read_(protected|sensitive)$/D';

    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache'];

    /**
     * Was die Ansicht für ein Feld zeigt; ohne Eintrag im Protokoll. Ob ein Wert vorhanden ist, steht nie darin.
     *
     * @param  array<string, list<string>>  $scopes  Geltungsbereiche des Datensatzes, wie bei {@see AccessRequest}
     * @return array{field: string, revealable: bool, second_factor: bool, purposes: list<string>} `revealable` false: «geschützt» ohne Knopf; `second_factor`: vorher frisch bestätigen; `purposes`: Auswahl, falls der Vorgang den Zweck nicht bestimmt
     */
    public static function describe(RoleClaim $claim, string $ability, string $field, string $recordId, array $scopes): array
    {
        $rule = self::rule($ability, $field);
        $revealable = AccessCheck::shows($claim, new AccessRequest($ability, $claim->organizationId, $scopes, [$recordId]))
            && ! self::restricted($claim, $ability, $recordId);

        return ['field' => $field, 'revealable' => $revealable, 'second_factor' => $revealable && $rule['sensitive'] && ! self::fresh($claim), 'purposes' => $revealable ? $rule['purposes'] : []];
    }

    /**
     * Wert anzeigen: prüft, protokolliert und ruft erst dann `$value` auf.
     *
     * @template T
     *
     * @param  array<string, list<string>>  $scopes
     * @param  Closure(): T  $value  liest genau dieses Feld dieses Datensatzes
     * @return T
     *
     * @throws ProblemException `forbidden`, `processing_restricted`, `step_up_required`, `validation_failed` (Zweck) oder `service_unavailable` (Protokoll nicht schreibbar)
     */
    public static function reveal(RoleClaim $claim, string $ability, string $field, string $recordId, array $scopes, Closure $value, ?string $purpose = null): mixed
    {
        $rule = self::rule($ability, $field);
        $purpose = $rule['sensitive'] && $purpose !== null && in_array($purpose, $rule['purposes'], true) ? $purpose : null;
        $decision = AccessCheck::reveal($claim, new AccessRequest($ability, $claim->organizationId, $scopes, [$recordId]),
            ['field' => $field, ...($purpose !== null ? ['purpose' => $purpose] : [])],
            // erst nach dem Recht: wer den Wert ohnehin nicht sehen darf, erfährt weder Einschränkung noch fehlenden Zweck
            fn (): ?string => match (true) {
                self::restricted($claim, $ability, $recordId) => self::RESTRICTED,
                $rule['sensitive'] && ! self::fresh($claim) => AccessDecision::STEP_UP,
                $rule['sensitive'] && $purpose === null => self::PURPOSE_MISSING,
                default => null,
            });
        if (! $decision->allowed) {
            throw match ($decision->reason) {
                self::RESTRICTED => ProblemException::common(403, 'processing_restricted', (string) __('eduksx::problems.processing_restricted'), self::HEADERS),
                AccessDecision::STEP_UP, AccessDecision::SECOND_FACTOR => ProblemException::common(423, 'step_up_required', (string) __('eduksx::auth.step_up_required'), self::HEADERS),
                self::PURPOSE_MISSING => ProblemException::common(422, 'validation_failed', (string) __('eduksx::problems.purpose_missing'), self::HEADERS, ['purpose' => [(string) __('eduksx::problems.purpose_missing')]]),
                AccessDecision::AUDIT_UNAVAILABLE => ProblemException::common(503, 'service_unavailable', '', self::HEADERS),
                default => ProblemException::common(403, 'forbidden', '', self::HEADERS),
            };
        }

        return $value();
    }

    /**
     * Wie {@see reveal()}, als fertige Antwort `{"data": {"field": …, "value": …}}` ohne Zwischenspeicher. Den Zweck liest sie aus
     * `$purpose` oder dem Feld `purpose` der Anfrage.
     *
     * @param  array<string, list<string>>  $scopes
     * @param  Closure(): (string|int|float|bool|array<array-key, mixed>|null)  $value
     *
     * @throws ProblemException
     * @throws LogicException bei GET oder mit der Kennung des Datensatzes in der Adresse
     */
    public static function respond(Request $request, RoleClaim $claim, string $ability, string $field, string $recordId, array $scopes, Closure $value, ?string $purpose = null): JsonResponse
    {
        if ($request->isMethodSafe()) {
            throw new LogicException('Geschützte Werte: nur mit POST, damit nichts auf Vorrat geladen und nichts zwischengespeichert wird (GW4).');
        }
        if ($recordId === '' || stripos(rawurldecode($request->getRequestUri()), $recordId) !== false || $request->query->count() > 0) {
            throw new LogicException('Geschützte Werte: Datensatz und Feld gehören in den Inhalt der Anfrage, nicht in die Adresse (KONZEPT-PROTOKOLLIERUNG §3a).');
        }
        $chosen = $purpose ?? $request->input('purpose');
        $shown = self::reveal($claim, $ability, $field, $recordId, $scopes, $value, is_string($chosen) ? $chosen : null);

        return new JsonResponse(['data' => ['field' => $field, 'value' => $shown]], 200, self::HEADERS, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Mängel der Einstellung `eduksx.protected_values` gegenüber dem Manifest.
     *
     * @return list<string>
     */
    public static function configurationProblems(): array
    {
        $problems = [];
        $manifest = (array) config('eduksx.access', []);
        foreach ((array) config('eduksx.protected_values', []) as $ability => $entry) {
            $ability = (string) $ability;
            $sensitive = str_ends_with($ability, '.read_sensitive');
            if (preg_match(self::RIGHT, $ability) !== 1) {
                $problems[] = "«{$ability}» ist kein Leserecht einer Feldgruppe (<ressource>.read_protected oder .read_sensitive, GW1).";

                continue;
            }
            if (! ($sensitive ? AccessManifest::sensitive($manifest, $ability) : AccessManifest::elevated($manifest, $ability))) {
                $problems[] = "Recht «{$ability}» fehlt im Manifest oder trägt dort nicht «".($sensitive ? 'sensitive' : 'elevated').'».';
            }
            $fields = is_array($entry) ? ($entry['fields'] ?? null) : null;
            $purposes = is_array($entry) ? ($entry['purposes'] ?? []) : [];
            if (! self::codes($fields) || $fields === []) {
                $problems[] = "Recht «{$ability}»: «fields» nennt mindestens ein Feld (Kleinbuchstaben, Ziffern, «_»).";
            }
            if (! self::codes($purposes) || ($sensitive ? $purposes === [] : $purposes !== [])) {
                $problems[] = "Recht «{$ability}»: ".($sensitive ? '«purposes» nennt mindestens einen festen Zweck als Code (GW3).' : 'Bei erhöhtem Schutz wird kein Zweck abgefragt (GW3).');
            }
            $both = $sensitive && self::codes($fields) ? array_values(array_filter($fields, fn (string $field): bool => self::alsoIn(self::sibling($ability), $field))) : [];
            if ($both !== []) {
                $problems[] = "Recht «{$ability}»: «".implode('», «', $both).'» steht auch in der anderen Feldgruppe. Ein Feld gehört zu genau einer (GW1).';
            }
        }

        return $problems;
    }

    /** @return array{sensitive: bool, purposes: list<string>} */
    private static function rule(string $ability, string $field): array
    {
        $entry = config('eduksx.protected_values', []);
        $entry = is_array($entry) ? ($entry[$ability] ?? null) : null;
        // fest hinterlegt: So zeigt niemand mit dem Recht der einen Feldgruppe ein Feld einer anderen an
        if (preg_match(self::RIGHT, $ability) !== 1 || ! is_array($entry) || ! self::codes($entry['fields'] ?? null) || ! in_array($field, $entry['fields'], true)) {
            throw new InvalidArgumentException('Geschützte Werte: Dieses Feld gehört nach `eduksx.protected_values` nicht zu diesem Leserecht.');
        }
        // sonst wäre ein besonders schützenswertes Feld über die mildere Gruppe ohne zweiten Faktor und Zweck zu sehen
        if (self::alsoIn(self::sibling($ability), $field)) {
            throw new InvalidArgumentException('Geschützte Werte: Dieses Feld steht in beiden Feldgruppen von `eduksx.protected_values`.');
        }
        // ohne Schutzstufe im Manifest gäbe es keinen Eintrag im Protokoll
        $manifest = (array) config('eduksx.access', []);
        if (! AccessManifest::sensitive($manifest, $ability) && ! AccessManifest::elevated($manifest, $ability)) {
            throw new InvalidArgumentException('Geschützte Werte: Dieses Leserecht trägt im Manifest weder «sensitive» noch «elevated».');
        }
        $purposes = $entry['purposes'] ?? [];

        // im Zweifel streng: das Merkmal aus dem Manifest genügt auch
        return ['sensitive' => str_ends_with($ability, '.read_sensitive') || AccessManifest::sensitive($manifest, $ability), 'purposes' => self::codes($purposes) ? $purposes : []];
    }

    /** Leserecht der anderen Feldgruppe derselben Ressource. */
    private static function sibling(string $ability): string
    {
        return substr($ability, 0, (int) strrpos($ability, '.')).(str_ends_with($ability, '.read_sensitive') ? '.read_protected' : '.read_sensitive');
    }

    private static function alsoIn(string $ability, string $field): bool
    {
        $entry = config('eduksx.protected_values', []);
        $entry = is_array($entry) ? ($entry[$ability] ?? null) : null;

        return is_array($entry) && is_array($entry['fields'] ?? null) && in_array($field, $entry['fields'], true);
    }

    /** @phpstan-assert-if-true list<string> $values */
    private static function codes(mixed $values): bool
    {
        return is_array($values) && array_is_list($values) && array_filter($values, fn (mixed $value): bool => ! is_string($value) || preg_match(self::CODE, $value) !== 1) === [];
    }

    private static function fresh(RoleClaim $claim): bool
    {
        return $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC'));
    }

    private static function restricted(RoleClaim $claim, string $ability, string $recordId): bool
    {
        return ProcessingRestrictions::restricted($claim->organizationId, substr($ability, 0, (int) strrpos($ability, '.')), array_values(array_unique([$recordId, strtolower($recordId), strtoupper($recordId)]))) !== [];
    }
}
