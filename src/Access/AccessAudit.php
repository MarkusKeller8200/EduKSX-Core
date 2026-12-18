<?php

namespace EduKSX\Core\Access;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Protokollpflicht der Zugriffsprüfung (docs/KONZEPT-ROLLEN.md «Sicherheitsprotokoll», E33, E68; #148, #157):
 * sagt, welche Entscheide ins Sicherheitsprotokoll gehören, und reicht sie an das angeschlossene Protokoll weiter.
 *
 *     AccessAudit::required($manifest, 'pupils.export', 'person', allowed: true);   // true: Recht verlangt `audit`
 *     AccessAudit::using(fn (array $entry) => …);                                   // Protokoll anschliessen (Etappe 2c)
 *
 * Protokollpflichtig sind (E33): jede Ablehnung; erlaubte Zugriffe mit privilegierten oder besonders
 * schützenswerten Rechten, mit Rechten der Rechteverwaltung (`access.*`), mit Rechten, die im Manifest `audit`
 * verlangen, im Plattformkontext, und alle erlaubten Zugriffe von Gästen und Servicekonten.
 *
 * Solange kein Protokoll angeschlossen ist oder das Schreiben misslingt, wird ein protokollpflichtiger Zugriff
 * verweigert (E68, R34): kein solcher Zugriff ohne Nachweis. Das Protokoll selbst (Tabelle, Inhalt, Aufbewahrung)
 * bringt Etappe 2c; der Eintrag hier ist {@see AccessDecision::forLog()} mit Art des Akteurs und Kontext – ohne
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
