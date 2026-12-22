<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Str;
use LogicException;

/**
 * Rechte-Inspektor im lokalen Betrieb (docs/KONZEPT-ROLLEN.md «Durchsetzung und Auditierung»; R19, R27, R31;
 * Etappe 8, #152): erklärt, warum ein Konto ein Recht hat oder nicht, und zeigt vor einer Änderung, welche Konten
 * Rechte gewinnen oder verlieren.
 *
 *     $erklaerung = AccessInspector::explain($organizationId, $konto, new AccessRequest('pupils.read', $organizationId, ['class' => ['class-3a']]), $wer);
 *     $betroffene = AccessInspector::affected($organizationId, RoleMappings::validate($id, $wer)['roles'], $wer);
 *
 * Regeln:
 *
 * - Beides verlangt `access.inspector.use` für die ganze Organisation ({@see GrantAuthority}) und steht im
 *   Sicherheitsprotokoll, auch der abgewiesene Versuch (E33): die Erklärung mit dem geprüften Konto als Ziel, die
 *   Vorschau mit den abgefragten Funktionsrollen. Ohne eingerichtetes Protokoll gibt es keine Auskunft.
 * - Der Inspektor zeigt Rollen, Zuweisungen, Geltungsbereiche und Gründe, nie Fachdaten und keine Namen. Verweise
 *   auf einzelne Lernende oder Beziehungen zeigt er nicht, frühere Zuweisungen nur {@see Assignments::OVERVIEW_DAYS}
 *   Tage lang und ohne die Werte ihrer Geltungsbereiche.
 * - Die Vorschau nennt nur Konten zu Funktionsrollen, die tatsächlich Rechte gewinnen oder verlieren.
 * - Wer das handelnde Konto ist und ob es frisch mit dem zweiten Faktor bestätigt hat, prüft das aufrufende Modul.
 * - Er rechnet mit dem, was jetzt gilt (Zuweisungen, Zuordnung, freigegebener Stand, Sperren), und löst keinen
 *   Zugriff aus: Im Zugriffsprotokoll des geprüften Kontos entsteht kein Eintrag.
 * - Der zweite Faktor des geprüften Kontos ist dem Inspektor nicht bekannt: Er rechnet, als wäre er bestätigt, und
 *   nennt unter `conditions`, wenn das Recht ihn verlangt. Ein Recht mit erhöhtem Schutz (E77 n) steht dort als
 *   eigenes Merkmal `elevated`, getrennt von «besonders schützenswert».
 *
 * Nur im lokalen Betrieb; mit Ident liefert Ident die Herkunft (E53).
 *
 * @experimental
 */
final class AccessInspector
{
    /** Bedingung: Das Recht verlangt eine frische Bestätigung mit dem zweiten Faktor. */
    public const STEP_UP = 'step_up';

    /** Bedingung: Der Zugriff wird protokolliert. */
    public const AUDIT = 'audit';

    /** Bedingung: Das Recht hat erhöhten Schutz (E77 n): Anmeldung mit zweitem Faktor, Referenz der Datensätze. */
    public const ELEVATED = 'elevated';

    private const REFUSED = 'Für diesen Schritt fehlt das Recht oder die Befugnis für die ganze Organisation (R26).';

    /**
     * Warum hat das Konto dieses Recht für dieses Objekt, oder warum nicht?
     *
     * @return array{allowed: bool, reason: string, ability: string, paths: list<array<string, mixed>>, rejected: list<array<string, string>>, conditions: list<string>, assignments: list<array{id: string, function_role: string|null, scopes: array<string, string>, valid_until: string|null, status: string}>}
     *
     * @throws MappingRefused
     */
    public static function explain(string $organizationId, string $subject, AccessRequest $request, string $by): array
    {
        $organizationId = self::prepare($organizationId, $by);
        if ($subject === '' || strlen($subject) > 255 || preg_match('/[@\s]/', $subject) === 1) {
            throw new MappingRefused(['Das geprüfte Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
        if (! self::authorized($organizationId, $by)) {
            SecurityLog::step('access.inspector.used', ['type' => 'account', 'id' => $subject], 'denied', $organizationId,
                ['ability' => $request->ability, ...(Str::isUuid($by) ? [] : ['by' => $by])], null, new Actor('user', Str::isUuid($by) ? $by : null));
            throw new MappingRefused([self::REFUSED]);
        }
        $manifest = self::manifest($organizationId);
        $ability = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$request->ability] ?? null) : null;
        if (strtolower($request->organizationId) !== $organizationId) {
            $decision = new AccessDecision(false, AccessDecision::NO_PATH, $request->ability);
        } else {
            $claim = LocalClaim::forAccount($organizationId, $subject);
            $decision = AccessResolver::decide($manifest, AccessState::allowed($claim), $request, $claim->actor, AccessState::isStale($organizationId, AccessState::LOCAL), true, true);
        }
        $conditions = [];
        if (is_array($ability) && ($ability['step_up'] ?? false) === true) {
            $conditions[] = self::STEP_UP;
        }
        if (is_array($ability) && ($ability['audit'] ?? false) === true) {
            $conditions[] = self::AUDIT;
        }
        if (is_array($ability) && ($ability[AccessManifest::ELEVATED] ?? false) === true) {
            $conditions[] = self::ELEVATED;
        }
        SecurityLog::step('access.inspector.used', ['type' => 'account', 'id' => $subject], 'ok', $organizationId,
            ['ability' => $request->ability, 'allowed' => $decision->allowed, ...(Str::isUuid($by) ? [] : ['by' => $by])], null,
            new Actor('user', Str::isUuid($by) ? $by : null));

        return [...$decision->explain(), 'conditions' => $conditions, 'assignments' => Assignments::overview($organizationId, $subject)];
    }

    /**
     * Vorschau einer Änderung (R31): Welche Konten sind betroffen, wenn diese Funktionsrollen Rechte gewinnen oder
     * verlieren? Die Wirkung je Funktionsrolle liefert {@see RoleMappings::validate()} bzw.
     * {@see ManifestReleases::impact()}; hier kommen die wirksamen Zuweisungen dazu.
     *
     * @param  array<string, array{gained: list<string>, lost: list<string>}>  $roles  Wirkung je Funktionsrolle
     * @return list<array{subject: string, assignment: string, function_role: string, scopes: array<string, string>, gained: list<string>, lost: list<string>}>
     *
     * @throws MappingRefused
     */
    public static function affected(string $organizationId, array $roles, string $by): array
    {
        $organizationId = self::prepare($organizationId, $by);
        $roles = array_filter($roles, fn (array $change): bool => $change['gained'] !== [] || $change['lost'] !== []);
        $keys = array_map(strval(...), array_keys($roles));
        sort($keys);
        if (! self::authorized($organizationId, $by)) {
            SecurityLog::step('access.inspector.previewed', null, 'denied', $organizationId,
                ['roles' => $keys, ...(Str::isUuid($by) ? [] : ['by' => $by])], null, new Actor('user', Str::isUuid($by) ? $by : null));
            throw new MappingRefused([self::REFUSED]);
        }
        $affected = [];
        foreach (Assignments::holders($organizationId, $keys) as $holder) {
            $affected[] = [
                'subject' => $holder['subject'], 'assignment' => $holder['id'], 'function_role' => $holder['function_role'], 'scopes' => $holder['scopes'],
                'gained' => $roles[$holder['function_role']]['gained'], 'lost' => $roles[$holder['function_role']]['lost'],
            ];
        }
        SecurityLog::step('access.inspector.previewed', null, 'ok', $organizationId,
            ['roles' => $keys, 'accounts' => count(array_unique(array_column($affected, 'subject'))), ...(Str::isUuid($by) ? [] : ['by' => $by])], null,
            new Actor('user', Str::isUuid($by) ? $by : null));

        return $affected;
    }

    /** @throws MappingRefused */
    private static function prepare(string $organizationId, string $by): string
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Inspektor: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; mit Ident liefert Ident die Herkunft.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Inspektor: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll gibt es keine Auskunft (E33).');
        }
        if (! Str::isUuid($organizationId) || $by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1
            || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new MappingRefused(['Organisation oder handelndes Konto fehlt.']);
        }

        return strtolower($organizationId);
    }

    private static function authorized(string $organizationId, string $by): bool
    {
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));

        return GrantAuthority::problems(AccessAdministration::INSPECTOR_USE, Assignments::effective($organizationId, $by), $whole, Module::key()) === [];
    }

    /**
     * Manifest, gegen das die Zugriffsprüfung für die Organisation rechnet ({@see AccessCheck}).
     *
     * @return array<array-key, mixed>
     */
    private static function manifest(string $organizationId): array
    {
        if (RoleMappings::enabled()) {
            return ManifestReleases::effective($organizationId);
        }
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }
}
