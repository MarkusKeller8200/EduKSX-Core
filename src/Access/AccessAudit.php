<?php

namespace EduKSX\Core\Access;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Protokollpflicht der Zugriffsprüfung (docs/KONZEPT-ROLLEN.md «Sicherheitsprotokoll», E33, E68; #148, #157):
 * sagt, welche Entscheide ins Sicherheitsprotokoll gehören, und reicht sie an das angeschlossene Protokoll weiter.
 *
 *     AccessAudit::required($manifest, 'pupils.export', 'person', allowed: true);   // true: Recht verlangt `audit`
 *     AccessAudit::toSecurityLog();                                                 // Sicherheitsprotokoll anschliessen (R43)
 *     AccessAudit::using(fn (array $entry) => …);                                   // oder ein eigenes Protokoll
 *
 * Protokollpflichtig sind (E33): jede Ablehnung; erlaubte Zugriffe mit privilegierten oder besonders
 * schützenswerten Rechten, mit Rechten der Rechteverwaltung (`access.*`), mit Rechten, die im Manifest `audit`
 * verlangen, im Plattformkontext, und alle erlaubten Zugriffe von Gästen und Servicekonten.
 *
 * Solange kein Protokoll angeschlossen ist oder das Schreiben misslingt, wird ein protokollpflichtiger Zugriff
 * verweigert (E68, R34): kein solcher Zugriff ohne Nachweis. Das Protokoll selbst ist das Sicherheitsprotokoll
 * ({@see toSecurityLog()}; Aufbewahrung 12 Monate nach E40); der Eintrag hier ist {@see AccessDecision::forLog()} mit Art des Akteurs und Kontext – ohne
 * Namen, Rollen und Geltungsbereiche.
 *
 * @experimental
 */
final class AccessAudit
{
    /** @var (Closure(array<string, mixed>): void)|null */
    private static ?Closure $writer = null;

    private static bool $warned = false;

    /**
     * Protokoll anschliessen; null trennt es wieder. Der Schreiber wirft, wenn er den Eintrag nicht sichern kann.
     *
     * @param  (Closure(array<string, mixed>): void)|null  $writer
     */
    public static function using(?Closure $writer): void
    {
        self::$writer = $writer;
    }

    /**
     * Sicherheitsprotokoll anschliessen (R43, #188): Jeder protokollpflichtige Entscheid wird ein Eintrag
     * `access.decision.allowed` bzw. `access.decision.denied` mit Recht, Grund, Zuweisungen, Konfigurationsversion und
     * Kontext. Ist das Protokoll nicht eingerichtet, wirft der Schreiber, und der Zugriff wird verweigert (E68).
     * Aufruf im ServiceProvider des Moduls.
     */
    public static function toSecurityLog(): void
    {
        self::using(static function (array $entry): void {
            if (! SecurityLog::installed()) {
                throw new RuntimeException('Sicherheitsprotokoll nicht eingerichtet.');
            }
            $allowed = ($entry['allowed'] ?? null) === true;
            $subject = is_string($entry['subject'] ?? null) ? $entry['subject'] : null;
            $kind = is_string($entry['actor'] ?? null) ? $entry['actor'] : null;
            $organization = is_string($entry['organization_id'] ?? null) && Str::isUuid($entry['organization_id']) ? $entry['organization_id'] : null;
            // nur bekannte Angaben: Was ein Aufrufer sonst mitgibt, gelangt nicht ins Protokoll
            $details = array_intersect_key($entry, array_flip(['ability', 'reason', 'assignments', 'configuration_version', 'context', 'query']));
            $uuid = $subject !== null && Str::isUuid($subject);
            if ($subject !== null && ! $uuid) {
                // Kennung ohne UUID (lokales Konto, Sitzung): als Angabe; eine UUID steht als handelnde Stelle im Eintrag
                $details[$kind === RoleClaim::GUEST ? 'session' : 'by'] = $subject;
            }
            SecurityLog::step('access.decision.'.($allowed ? 'allowed' : 'denied'), null, $allowed ? 'ok' : 'denied', $organization,
                array_filter($details, fn (mixed $value): bool => $value !== null && $value !== []), null,
                new Actor(match ($kind) {
                    RoleClaim::PERSON => 'user',
                    RoleClaim::SERVICE => 'service',
                    RoleClaim::GUEST => 'guest',
                    default => 'unknown',
                }, $uuid ? $subject : null));
        });
    }

    public static function connected(): bool
    {
        return self::$writer !== null;
    }

    /**
     * Gehört dieser Entscheid ins Protokoll (E33)? Bei unlesbarem Manifest oder unbekanntem Recht: ja.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function required(array $manifest, string $ability, string $actor, bool $allowed): bool
    {
        if (! $allowed || $actor !== RoleClaim::PERSON || str_starts_with($ability, 'access.')) {
            return true;
        }
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;
        if (! is_array($definition) || AccessManifest::context($manifest, $ability) !== 'organization') {
            return true;
        }

        return ($definition['protection'] ?? null) !== 'normal' || ($definition['sensitive'] ?? null) !== false || ($definition['audit'] ?? null) !== false;
    }

    /**
     * Entscheid mit den technischen Referenzen des Akteurs an das Protokoll geben (ohne Namen, Rollen und
     * Geltungsbereiche): Art und Referenz des Akteurs (`sub`, bei Gästen die Gastsitzung), Organisation,
     * Konfigurationsversion und Kontext. Zeitpunkt, Modul und Korrelations-ID ergänzt das Protokoll (Etappe 2c).
     *
     * @param  array<string, mixed>  $extra
     */
    public static function record(AccessDecision $decision, RoleClaim|PlatformClaim|null $claim, string $context, array $extra = []): bool
    {
        return self::write([
            ...$decision->forLog(),
            'actor' => $claim?->actor,
            'subject' => $claim === null ? null : ($claim->actor === RoleClaim::GUEST ? $claim->sessionId : $claim->subject),
            'organization_id' => $claim instanceof RoleClaim ? $claim->organizationId : null,
            'configuration_version' => $claim?->version,
            'context' => $context,
            ...$extra,
        ]);
    }

    /**
     * Eintrag an das angeschlossene Protokoll geben; false, wenn keines angeschlossen ist oder es nicht schreiben
     * konnte.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function write(array $entry): bool
    {
        if (self::$writer === null) {
            if (! self::$warned) {
                self::$warned = true;   // einmal je Prozess, nicht je Zugriff
                Log::warning('eduksx.access_audit.not_connected');
            }

            return false;
        }
        try {
            (self::$writer)($entry);
        } catch (Throwable $e) {
            Log::error('eduksx.access_audit.failed', ['exception' => $e::class]);

            return false;
        }

        return true;
    }
}
