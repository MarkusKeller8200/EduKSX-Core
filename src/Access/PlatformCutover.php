<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Mail\MailDelivery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Lokale Plattformrollen beim Anschluss an Ident (Architektur KONZEPT-ROLLEN §8p PE1 bis PE8; docs/KONZEPT-ROLLEN.md F139;
 * #563). Der Beginn ist das Eintragen der Adresse von Ident, der Stichtag der Wechsel auf `mixed` oder `federated`,
 * spätestens {@see LocalStanding::TRANSITION_DAYS} Tage nach dem Beginn. Am Stichtag:
 *
 * - ruhen alle lokalen Plattformrollen ausser den fachlichen nach PE6 und der festen Rolle der Notfallkonten
 *   ({@see DormantAssignments::run()});
 * - verfallen offene Anträge und Vorschläge für Rollen, die nicht bleiben (PE5);
 * - ruhen die Plattformrollen der Servicekonten; ihre Tokens widerruft `Service\ServicePlatformRoles` (PE6).
 *
 * @internal
 */
final class PlatformCutover
{
    /** Ab diesem Tag nach dem Beginn meldet das Modul täglich, dass der Stichtag naht (PE4). */
    public const WARN_FROM_DAY = 20;

    /** Grund im Sicherheitsprotokoll für verfallene Anträge und Vorschläge («Anschluss an Ident»). */
    public const REASON = 'ident';

    /** Ist der Stichtag erreicht? Ohne festgehaltenen Beginn ja: Dann wirkt lokal nichts, was nicht bleibt. */
    public static function reached(): bool
    {
        if (! AccessState::connected()) {
            return false;
        }
        $end = self::endsAt();

        return AuthMode::current() !== 'local' || $end === null || CarbonImmutable::now('UTC')->greaterThanOrEqualTo($end);
    }

    /**
     * Darf der Stichtag etwas festschreiben, also ruhen und verfallen lassen? Nicht bei einem Fehler der Einstellungen (Aussteller,
     * Manifest) oder ohne festgehaltenen Beginn im Modus `local`: Dann wirkt eine Rolle nicht, bleibt aber erhalten (#474).
     */
    public static function settles(): bool
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);

        return self::reached() && ! IdentAccounts::misconfigured() && AccessManifest::isValid($manifest)
            && (AuthMode::current() !== 'local' || self::endsAt() !== null);
    }

    /**
     * Bleibt die Rolle dieses Kontos lokal (PE6)? null: nicht feststellbar, weil das Modul seine Konten nicht nennt oder der
     * lokale Teil neben Ident ausgeschaltet ist.
     */
    public static function stays(string $actor, string $subject, string $role): ?bool
    {
        if ($actor !== Assignment::PERSON || ! in_array($role, PlatformAssignments::lightRoles(), true)) {
            return false;
        }
        if (! AccessState::beside() || ! Federation::accounts() instanceof ModeAccounts) {
            return AuthMode::current() === 'federated' ? false : null;
        }

        return ! LocalStanding::isEmergency($subject) && LocalStanding::allowsPlatformRole($subject, $role);
    }

    /** Spätester Stichtag; null ohne festgehaltenen Beginn. */
    public static function endsAt(): ?CarbonImmutable
    {
        return IdentTransitions::startedAt(AccessState::PLATFORM)?->addDays(LocalStanding::TRANSITION_DAYS);
    }

    /**
     * Offene Anträge und Vorschläge für Rollen, die nicht lokal bleiben, verfallen lassen (PE5). Läuft vor dem Ruhen, auch für
     * Anträge, die schon ruhen.
     *
     * @return int Anzahl der verfallenen Anträge und Vorschläge
     */
    public static function expireOpen(): int
    {
        if (! self::settles()) {
            return 0;
        }
        $count = RoleProposals::expireForIdent();
        if (! KnownTables::has(PlatformAssignments::TABLE)) {
            return $count;
        }
        foreach (DB::table(PlatformAssignments::TABLE)->where('state', PlatformAssignments::REQUESTED)
            ->where('valid_until', '>', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'))->orderBy('id')->get() as $row) {
            if (self::stays((string) $row->actor, (string) $row->subject, (string) $row->role) === false) {
                $count += DormantAssignments::expireRequest($row) ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * Ab dem 20. Tag täglich an die Funktionsadresse des Betriebs: Wann die lokalen Plattformrollen ruhen (PE4). Höchstens
     * einmal am Tag.
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     */
    public static function remind(): bool
    {
        $end = AccessState::connected() ? self::endsAt() : null;
        $now = CarbonImmutable::now('UTC');
        $key = 'eduksx:platform-cutover:'.$now->format('Y-m-d');
        if ($end === null || self::reached() || (PlatformRelease::applies() && PlatformRelease::missing() === []) || $now->lessThan($end->subDays(LocalStanding::TRANSITION_DAYS - self::WARN_FROM_DAY))
            || ! Cache::add($key, 1, 86400)) {
            return false;
        }

        $sent = self::mail(PlatformCutoverMail::DUE, self::openRoles(), $end);
        if (! $sent) {
            Cache::forget($key);   // der nächste Lauf versucht es nochmals
        }

        return $sent;
    }

    /** Anzahl der Rollen, die ruhen, an die Funktionsadresse (PE8). */
    public static function report(int $rested): void
    {
        if ($rested > 0) {
            self::mail(PlatformCutoverMail::RESTED, $rested, CarbonImmutable::now('UTC'));
        }
    }

    /** Wie viele lokale Plattformrollen ruhen mit dem Stichtag? Fachliche nach PE6 und feste Rollen zählen nicht. */
    private static function openRoles(): int
    {
        if (! KnownTables::has(PlatformAssignments::TABLE)) {
            return 0;
        }

        return DB::table(PlatformAssignments::TABLE)->whereNull(PlatformAssignments::TABLE.'.dormant_at')->whereIn('state', [PlatformAssignments::ACTIVE, PlatformAssignments::SUSPENDED])
            ->where('tier', '<>', EmergencyRole::TIER)->where('valid_until', '>', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'))
            ->where(fn ($query) => $query->where('actor', '<>', Assignment::PERSON)->orWhereNotIn('role', PlatformAssignments::lightRoles()))->count();
    }

    private static function mail(string $kind, int $count, CarbonImmutable $at): bool
    {
        $sent = false;
        foreach (CommandProof::contacts() as $address) {
            try {
                Mail::to($address)->queue((new PlatformCutoverMail($kind, $count, $at->toIso8601String()))->afterCommit());
                $sent = $sent || MailDelivery::reaches($address);   // in der Warteschlange heisst nicht verschickt (#672)
            } catch (Throwable $e) {
                rescue(fn () => Log::warning('eduksx.platform_cutover.notice_failed', ['exception' => $e::class]), report: false);   // nie der Text: er kann die Adresse nennen
            }
        }
        if (! $sent) {
            Log::warning('eduksx.platform_cutover.notice_missing', ['kind' => $kind, 'count' => $count]);
        }

        return $sent;
    }
}
