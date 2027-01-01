<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

/**
 * Zugriffsprüfung nach dem neuen Rollenmodell aus einem geprüften Claim (docs/KONZEPT-ROLLEN.md «Einheitliche
 * serverseitige Prüfung», Etappe 2a, #148): verbindet Manifest (`eduksx.access`, Schema 2), Claim ({@see RoleClaim}),
 * Sperrstand ({@see AccessState}) und die reine Auswertung ({@see AccessResolver}).
 *
 *     $claim = RoleClaim::read($claims, Module::key(), $organizationId, $audience);
 *     AccessCheck::decide($claim, new AccessRequest('pupils.read', $organizationId, ['class' => ['class-3a']]))->allowed;
 *     AccessCheck::scopes($claim, new AccessRequest('pupils.read', $organizationId), ['class', 'site']);   // für die Abfrage
 *     AccessCheck::decidePlatform(PlatformClaim::read($claims, Module::key(), $audience), 'tenants.manage')->allowed;
 *
 * Geprüft wird jedes Mal neu gegen den lokalen Sperrstand: gesperrte Konten, Zuweisungen, Rollen, Gastsitzungen und
 * das Modul, die Konfigurationsversion (E56) und ob der Stand veraltet ist (R38). Die Art des Akteurs (E60) und Step-up
 * (zweiter Faktor, höchstens 15 Minuten alt, R7) liest die Prüfung aus dem Token. Der Claim muss zur Organisation der
 * Frage gehören (R22). Rechte im Plattformkontext prüft `decidePlatform()` gegen den eigenen Claim und den eigenen
 * Sperrstand (R45, E61, E62). Ohne eingeschalteten Sperrstand (`eduksx.access_state.enabled`) wird alles verweigert (R34),
 * ebenso bei lokalem Betrieb in Produktion ohne eigene Bestätigung (E59). Protokollpflichtige Zugriffe (E33) gehen an
 * {@see AccessAudit}; ohne angeschlossenes Protokoll werden sie verweigert (E68). Ein Recht mit erhöhtem Schutz (`elevated`,
 * E77) verlangt die Anmeldung mit zweitem Faktor und die Referenzen der Datensätze (UUID oder ULID) in
 * {@see AccessRequest::$records}; sie stehen mit dem Merkmal und der Zweckkategorie im Protokoll, nie ein Feldinhalt.
 * Nennt das Token die Geltungsbereiche nur per Verweis (`scopes_by_reference`, IA14), löst die Prüfung ihn über
 * {@see AccessOrigin} auf, sobald es darauf ankommt; das Modul nennt dafür `pupil` bzw. `relation` des Objekts. Gelingt es
 * nicht, gibt der Eintrag kein Recht.
 * `scopes()` verweigert ein Recht mit erhöhtem Schutz: Das Modul schränkt die Abfrage mit dem Grundrecht ein und prüft jeden
 * Datensatz einzeln mit `decide()`, bevor es Felder mit erhöhtem Schutz ausgibt. Noch nicht angeschlossen sind die Gates von Laravel und die Anmeldung (#162): Module rufen
 * diese Klasse erst produktiv auf, wenn Etappe 2a abgeschlossen ist.
 *
 * @experimental
 */
final class AccessCheck
{
    /**
     * Höchstzahl der Datensätze je Prüfung mit erhöhtem Schutz (E77 k). Mehr Datensätze, auch bei einem Export, prüft
     * das Modul in Teilen; jede Teilprüfung steht mit ihren Referenzen im Protokoll.
     */
    public const MAX_RECORDS = 100;

    public static function decide(RoleClaim $claim, AccessRequest $request): AccessDecision
    {
        [$decision, $extra] = self::evaluate($claim, $request, $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC')));

        return self::audited($decision, $claim, 'organization', $extra);
    }

    /**
     * Wie {@see decide()}, für die Anzeige eines einzelnen geschützten Werts (#556): ein Eintrag mit Feld und Zweck, auch bei einem besonders
     * schützenswerten Recht mit der Referenz des Datensatzes. `$refuse` nennt nach dem Recht weitere Gründe, nichts anzuzeigen.
     *
     * @internal für {@see ProtectedValues}
     *
     * @param  array{field: string, purpose?: string}  $display
     * @param  Closure(): ?string  $refuse
     */
    public static function reveal(RoleClaim $claim, AccessRequest $request, array $display, Closure $refuse): AccessDecision
    {
        [$decision, $extra] = self::evaluate($claim, $request, $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC')));
        $records = self::records($request->records);
        $reason = $decision->allowed ? ($records === [] ? AccessDecision::RECORDS_MISSING : $refuse()) : null;
        if ($reason !== null) {
            $decision = new AccessDecision(false, $reason, $decision->ability);
        }

        return self::audited($decision, $claim, 'organization', [...$extra, 'records' => $records, ...$display, 'display' => true]);
    }

    /**
     * Gilt das Recht voraussichtlich? Nur für die Anzeige (Knopf, Menüpunkt; E107, #431): dieselbe Rechnung wie
     * {@see decide()}, ohne Eintrag im Protokoll. Der zweite Faktor gilt dabei als bestätigt, weil ihn erst die Aktion
     * verlangt. Gibt nie einen Zugriff frei; vor der Aktion prüft decide() bzw. das Gate. Module nutzen
     * {@see AccessGates::shows()}.
     *
     * @internal
     */
    public static function shows(RoleClaim $claim, AccessRequest $request): bool
    {
        return self::evaluate($claim, $request, true, true)[0]->allowed;
    }

    /**
     * Geltende Einträge des Claims mit den Rechten, die jeder gibt; für die Rechteübersicht der Person (#506). Dieselben
     * Bedingungen wie {@see decide()} und {@see decidePlatform()}, wie bei {@see shows()} ohne Protokoll und mit bestätigtem
     * zweitem Faktor. Gibt nie einen Zugriff frei.
     *
     * @internal für {@see RightsOverview}
     *
     * @return list<array{ClaimEntry|PlatformEntry, list<string>}>
     */
    public static function effectiveRights(RoleClaim|PlatformClaim $claim): array
    {
        if (! AccessState::enabled() || AccessState::localUnconfirmed() || ! AccessSession::accepts($claim)) {
            return [];
        }
        // auch Verweise auflösen (IA14): sonst stünde die Rolle ohne ihre Rechte da; Kind und Beziehung gibt die Übersicht nie aus
        $entries = $claim instanceof PlatformClaim ? AccessState::allowedPlatform($claim) : AccessOrigin::resolve($claim, AccessState::allowed($claim));
        $stale = AccessState::isStale($claim instanceof PlatformClaim ? AccessState::PLATFORM : $claim->organizationId, AccessState::sourceOf($claim));

        return AccessResolver::rights(self::manifest($claim), $entries, $claim->actor, $stale);
    }

    /**
     * Rechnung ohne Protokoll: Entscheid und Angaben für das Protokoll.
     *
     * @return array{AccessDecision, array<string, mixed>}
     */
    private static function evaluate(RoleClaim $claim, AccessRequest $request, bool $stepUp, bool $display = false): array
    {
        // frühe Ablehnungen ohne Datenbank: das Merkmal steht schon im Manifest der Konfiguration
        $extra = self::elevatedDetails(self::manifest(), $request, false);
        if (! AccessState::enabled()) {
            return [new AccessDecision(false, AccessDecision::STATE_DISABLED, $request->ability), $extra];
        }
        if (AccessState::localUnconfirmed()) {
            return [new AccessDecision(false, AccessDecision::LOCAL_UNCONFIRMED, $request->ability), $extra];
        }
        if (! AccessSession::accepts($claim)) {
            return [new AccessDecision(false, AccessDecision::SOURCE, $request->ability), $extra];
        }
        if (strtolower($request->organizationId) !== $claim->organizationId) {
            return [new AccessDecision(false, AccessDecision::NO_PATH, $request->ability), $extra];
        }
        if ($extra !== [] && $extra['records'] === []) {
            // erhöhter Schutz: ohne Referenz der Datensätze kein vollständiger Nachweis, also kein Zugriff (E77 k, E68)
            return [new AccessDecision(false, AccessDecision::RECORDS_MISSING, $request->ability), $extra];
        }
        $manifest = self::manifest($claim);
        $extra = self::elevatedDetails($manifest, $request, false);
        if ($extra !== [] && $extra['records'] === []) {
            return [new AccessDecision(false, AccessDecision::RECORDS_MISSING, $request->ability), $extra];
        }

        $entries = AccessState::allowed($claim);
        $stale = AccessState::isStale($claim->organizationId, AccessState::sourceOf($claim));
        if ($claim->actor === RoleClaim::GUEST && AccessManifest::guestEntry($manifest, $request->ability)) {
            // einzige Ausnahme für Gäste (UT9): eigener Weg, im Protokoll mit dem Datensatz, nie mit Werten
            $records = self::records($request->records);

            return [GuestEntries::decide($claim, $request, $manifest, $entries, $records, $stale, $display), ['sensitive' => true, 'records' => $records]];
        }
        $decide = function (array $rights) use (&$entries, $request, $claim, $stale, $stepUp): AccessDecision {
            return AccessResolver::decide($rights, $entries, $request, $claim->actor, $stale, $stepUp, $claim->secondFactor);
        };

        $decision = self::released($claim, $manifest, $decide);
        // erst wenn es ohne Verweise nicht reicht und nur noch der Geltungsbereich offen ist (IA14, #561)
        if (! $decision->allowed && in_array($decision->reason, [AccessDecision::NO_PATH, AccessDecision::BASE_MISSING, AccessDecision::NOT_RELEASED], true)) {
            $open = AccessResolver::unresolved($manifest, $entries, $request);
            if ($open !== []) {
                $entries = AccessOrigin::resolve($claim, $entries, $open);
                $decision = self::released($claim, $manifest, $decide);
            }
        }

        return [$decision, $extra + self::sensitiveDetails($manifest, $request->ability)];
    }

    /**
     * Prüfung eines Rechts im Plattformkontext aus dem Claim `eduksx_platform` (R45, E61) gegen den Sperrstand der
     * Plattform für dieses Modul (E62): gesperrte Konten, Zuweisungen, Rollen und das Modul, die
     * Konfigurationsversion der Plattform, und ein veralteter Stand verweigert alles.
     */
    public static function decidePlatform(PlatformClaim $claim, string $ability): AccessDecision
    {
        return self::audited(self::evaluatePlatform($claim, $ability, $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC'))), $claim, 'platform');
    }

    /**
     * Wie {@see shows()}, für ein Recht im Plattformkontext.
     *
     * @internal
     */
    public static function showsPlatform(PlatformClaim $claim, string $ability): bool
    {
        return self::evaluatePlatform($claim, $ability, true)->allowed;
    }

    private static function evaluatePlatform(PlatformClaim $claim, string $ability, bool $stepUp): AccessDecision
    {
        if (! AccessState::enabled()) {
            return new AccessDecision(false, AccessDecision::STATE_DISABLED, $ability);
        }
        if (AccessState::localUnconfirmed()) {
            return new AccessDecision(false, AccessDecision::LOCAL_UNCONFIRMED, $ability);
        }
        if (! AccessSession::accepts($claim)) {
            return new AccessDecision(false, AccessDecision::SOURCE, $ability);
        }

        $entries = AccessState::allowedPlatform($claim);
        $stale = AccessState::isStale(AccessState::PLATFORM, AccessState::sourceOf($claim));

        return self::released($claim, self::manifest($claim), fn (array $rights): AccessDecision => AccessResolver::decidePlatform($rights, $entries, $ability, $claim->actor, $stale, $stepUp));
    }

    /**
     * Entscheid nach dem freigegebenen Stand; scheitert eine Rolle aus Ident nur an der fehlenden Freigabe, mit eigenem
     * Grund (Architektur KONZEPT-ROLLEN §8k FS10).
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  Closure(array<array-key, mixed>): AccessDecision  $decide
     */
    private static function released(RoleClaim|PlatformClaim $claim, array $manifest, Closure $decide): AccessDecision
    {
        $decision = $decide($manifest);
        if ($decision->allowed || AccessState::sourceOf($claim) !== AccessState::IDENT || ! $decide(self::manifest())->allowed) {
            return $decision;
        }

        return new AccessDecision(false, AccessDecision::NOT_RELEASED, $decision->ability, [], $decision->rejected);
    }

    /**
     * Feste Rechte des Core für das Protokoll der Plattform (Architektur RO16, PP1; #343): ein Weg ist ein Eintrag des
     * Claims mit der Rolle {@see PlatformAudit::ROLE}. Nur Personen, immer mit frischem zweitem Faktor; ein veralteter
     * Sperrstand der Plattform verweigert alles (E62). Nie vererbt, nie delegiert; immer im Protokoll.
     */
    public static function decidePlatformAudit(PlatformClaim $claim, string $right): AccessDecision
    {
        if (! in_array($right, PlatformAudit::RIGHTS, true)) {
            return self::audited(new AccessDecision(false, AccessDecision::UNKNOWN_ABILITY, $right), $claim, 'platform');
        }
        if (! AccessState::enabled()) {
            return self::audited(new AccessDecision(false, AccessDecision::STATE_DISABLED, $right), $claim, 'platform');
        }
        if (AccessState::localUnconfirmed()) {
            return self::audited(new AccessDecision(false, AccessDecision::LOCAL_UNCONFIRMED, $right), $claim, 'platform');
        }
        $decision = match (true) {
            ! AccessSession::accepts($claim) => new AccessDecision(false, AccessDecision::SOURCE, $right),
            ! PlatformAudit::available() => new AccessDecision(false, AccessDecision::ORGANIZATION, $right),
            $claim->actor !== RoleClaim::PERSON => new AccessDecision(false, AccessDecision::ACTOR, $right),
            AccessState::isStale(AccessState::PLATFORM, AccessState::sourceOf($claim)) => new AccessDecision(false, AccessDecision::STALE, $right),
            ! $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC')) => new AccessDecision(false, AccessDecision::STEP_UP, $right),
            default => null,
        };
        if ($decision === null) {
            $paths = [];
            foreach (AccessState::allowedPlatform($claim) as $entry) {
                if ($entry->role === PlatformAudit::ROLE) {
                    $paths[] = ['assignment' => $entry->assignment, 'role' => $entry->role, 'source_role' => '', 'inherited' => false, 'delegated' => false, 'scopes' => []];
                }
            }
            $decision = new AccessDecision($paths !== [], $paths !== [] ? AccessDecision::ALLOWED : AccessDecision::NO_PATH, $right, $paths);
        }

        return self::audited($decision, $claim, 'platform');
    }

    /**
     * Nutzung eines laufenden Notfallzugriffs des Plattformbetriebs (R8, E42, E79, F90; {@see EmergencyGrants}): nur
     * für das Konto des Zugriffs, nur in seiner Organisation und mit den Rechten seines Umfangs, mit frischem zweitem
     * Faktor, aktuellem Sperrstand der Plattform und den Referenzen der Datensätze. Jede erlaubte Nutzung steht als
     * `access.emergency_used` im Sicherheitsprotokoll; kann sie nicht geschrieben werden, wird verweigert (E68). Ohne
     * laufenden Notfallzugriff hat ein Plattformkonto keinen Weg zu Rechten einer Organisation (R45). Abgelehnte
     * Nutzungen schreibt diese Prüfung nicht ins Protokoll (kein Weg über {@see AccessAudit}); Beginn, Ende und Entzug
     * stehen dort ohnehin.
     */
    public static function decideEmergency(PlatformClaim $claim, AccessRequest $request): AccessDecision
    {
        return EmergencyGrants::decide($claim, $request);
    }

    /**
     * Ablehnung ohne verwertbaren Claim oder mit einem Objekt, das nicht verstanden wird (für {@see AccessGates}):
     * gekennzeichnet und, soweit ein Protokoll angeschlossen ist, vermerkt (E33).
     *
     * @internal
     */
    public static function denied(string $ability, RoleClaim|PlatformClaim|null $claim, string $context): AccessDecision
    {
        return self::audited(new AccessDecision(false, AccessDecision::NO_PATH, $ability), $claim, $context);
    }

    /**
     * Geltungsbereiche je zulässigem Weg für die Einschränkung von Abfragen; leer = nichts sichtbar. `$types` nennt
     * die Typen, die das Modul in seine Abfrage übersetzt; Wege mit anderen Typen entfallen (R21, R34).
     *
     * @param  list<string>  $types
     * @return list<array<string, string>>
     */
    public static function scopes(RoleClaim $claim, AccessRequest $request, array $types): array
    {
        $paths = ['scopes' => [], 'assignments' => []];
        $manifest = self::manifest($claim);
        if (AccessManifest::elevated(self::manifest(), $request->ability) || AccessManifest::elevated($manifest, $request->ability)) {
            // erhöhter Schutz (E77 k): keine Abfrage über Geltungsbereiche, weil sie keine Referenzen der Datensätze nennt.
            // Das Modul grenzt mit dem Grundrecht ein und prüft je Datensatz mit decide().
            AccessAudit::record(new AccessDecision(false, AccessDecision::RECORDS_MISSING, $request->ability, audit: true), $claim, 'organization',
                [...self::elevatedDetails($manifest, $request, true), 'query' => true]);

            return [];
        }
        if (AccessState::enabled() && ! AccessState::localUnconfirmed() && AccessSession::accepts($claim) && strtolower($request->organizationId) === $claim->organizationId) {
            $entries = AccessState::allowed($claim);
            $open = AccessResolver::unresolved($manifest, $entries, $request, $types);
            $entries = $open === [] ? $entries : AccessOrigin::resolve($claim, $entries, $open);
            $paths = AccessResolver::scopePaths($manifest, $entries, $request, $types, $claim->actor, AccessState::isStale($claim->organizationId, AccessState::sourceOf($claim)), $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC')), $claim->secondFactor);
        }
        $allowed = $paths['scopes'] !== [];
        if (! AccessAudit::required(self::manifest(), $request->ability, $claim->actor, $allowed)) {
            return $paths['scopes'];
        }
        $decision = new AccessDecision($allowed, $allowed ? AccessDecision::ALLOWED : AccessDecision::NO_PATH, $request->ability, audit: true);

        // protokollpflichtige Abfrage: ohne Nachweis nichts sichtbar (E68)
        return AccessAudit::record($decision, $claim, 'organization', [...self::elevatedDetails($manifest, $request, true), ...($allowed ? self::sensitiveDetails($manifest, $request->ability) : []),
            'assignments' => $paths['assignments'], 'query' => true]) ? $paths['scopes'] : [];
    }

    /**
     * Protokollpflicht (E33, E68): Der Entscheid wird gekennzeichnet und an das angeschlossene Protokoll gegeben. Ein
     * erlaubter, protokollpflichtiger Zugriff wird verweigert, wenn kein Protokoll angeschlossen ist oder es nicht
     * schreiben konnte. Ablehnungen bleiben Ablehnungen, auch ohne Protokoll.
     *
     * @param  array<string, mixed>  $extra  Zusätzliche Angaben für das Protokoll ({@see elevatedDetails()})
     */
    private static function audited(AccessDecision $decision, RoleClaim|PlatformClaim|null $claim, string $context, array $extra = []): AccessDecision
    {
        if (! AccessAudit::required(self::manifest(), $decision->ability, $claim === null ? '' : $claim->actor, $decision->allowed)) {
            return $decision;
        }
        $decision = new AccessDecision($decision->allowed, $decision->reason, $decision->ability, $decision->paths, $decision->rejected, true);
        if (! $decision->allowed) {
            unset($extra['sensitive']);   // Ablehnungen bleiben bei 12 Monaten (E81)
        } elseif ($context === 'platform') {
            $extra += self::sensitiveDetails(self::manifest(), $decision->ability);   // Organisation: schon in decide() und scopes()
            if ($claim !== null && AllowedRepeats::combinable(self::manifest(), $decision->ability, $claim->actor)) {
                $extra['combine'] = true;   // gleiche Zugriffe je Zeitfenster ein Eintrag (E105)
            }
        }
        if (AccessAudit::record($decision, $claim, $context, $extra) || ! $decision->allowed) {
            return $decision;
        }

        return new AccessDecision(false, AccessDecision::AUDIT_UNAVAILABLE, $decision->ability, [], $decision->rejected, true);
    }

    /**
     * Angaben für das Protokoll bei erhöhtem Schutz (E77 k): Merkmal, Zweckkategorie, Referenzen der Datensätze und
     * ob das Recht exportiert (dann Kategorie «Besonders schützenswerte Daten und Bekanntgaben», E77 l). Leer, wenn
     * das Recht keinen erhöhten Schutz hat. `records` ist leer, wenn die Anfrage keine gültigen Referenzen nennt.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array{elevated: true, category: string, records: list<string>, export: bool}|array{}
     */
    private static function elevatedDetails(array $manifest, AccessRequest $request, bool $query): array
    {
        if (! AccessManifest::elevated($manifest, $request->ability)) {
            return [];
        }
        /** @var array<string, mixed> $definition */
        $definition = $manifest['abilities'][$request->ability];
        $records = $query ? [] : self::records($request->records);

        return ['elevated' => true, 'category' => is_string($definition['category'] ?? null) ? $definition['category'] : '', 'records' => $records, 'export' => AccessManifest::exports($manifest, $request->ability)];
    }

    /**
     * Merkmal für das Protokoll bei besonders schützenswerten Rechten (E81): Ein erlaubter Zugriff steht dann als
     * `access.decision.sensitive` in der Kategorie «Besonders schützenswerte Daten und Bekanntgaben» (ab Werk 5 Jahre).
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array{sensitive: true}|array{}
     */
    private static function sensitiveDetails(array $manifest, string $ability): array
    {
        return AccessManifest::sensitive($manifest, $ability) ? ['sensitive' => true] : [];
    }

    /**
     * Gültige Referenzen der Datensätze (DB-Standard B11): 1 bis {@see MAX_RECORDS} UUID oder ULID, nie ein Name oder
     * ein Feldinhalt; sonst leer, und das Recht mit erhöhtem Schutz wird verweigert.
     *
     * @param  array<array-key, mixed>  $records
     * @return list<string>
     */
    private static function records(array $records): array
    {
        return self::recordRefs($records);
    }

    /**
     * Wie records(), für den Notfallzugriff ({@see EmergencyGrants}).
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $records
     * @return list<string>
     */
    public static function recordRefs(array $records): array
    {
        if ($records === [] || count($records) > self::MAX_RECORDS || ! array_is_list($records)) {
            return [];
        }
        $clean = [];
        foreach ($records as $record) {
            if (! is_string($record) || ! (Str::isUuid($record) || Str::isUlid($record))) {
                return [];
            }
            $clean[] = $record;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Manifest des Moduls; mit Claim der für ihn freigegebene Stand (R29): bei Claims aus Ident der Stand von Ident, sonst
     * der lokale ({@see ReleasedRights}, E113).
     *
     * @return array<array-key, mixed>
     */
    private static function manifest(RoleClaim|PlatformClaim|null $claim = null): array
    {
        return $claim === null ? ReleasedRights::manifest() : ReleasedRights::forClaim($claim);
    }
}
