<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\InvalidSchemaData;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Lokaler Sperr- und Sicherheitsversionsstand (docs/KONZEPT-ROLLEN.md «Claim und Entzug» und «Abgrenzung Ident und
 * Core»; R18, R38, R39, E52; #148). Ident führt den massgebenden Stand; der Core hält eine Kopie und prüft jeden
 * geschützten Zugriff dagegen, ohne Ident bei jeder Anfrage zu fragen.
 *
 * Der Stand kommt auf drei Wegen:
 *
 * - **Meldung** `ident.access.changed` über S4: `applyEvent()`; Core hängt sich selbst an, wenn der Baustein ein ist
 * - **Abgleich** `GET /api/v1/access/state` bei Ident: `sync()` holt ab (jede Minute und sofort bei einer Lücke) und
 *   übernimmt die Antwort mit `applyState()` (`spec/v2/access-state`)
 * - **Lokaler Betrieb** ohne Ident (`eduksx.access_state.local`, nur ohne Adresse von Ident): `record()` schreibt
 *   unmittelbar
 *
 *     AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $sub);   // bekannte Sperre: nie erlaubt
 *     AccessState::isStale($organizationId);    // true: privilegierte und besonders schützenswerte Rechte verweigern
 *     AccessState::allowed($claim);             // Einträge des Claims ohne gesperrte Konten, Zuweisungen, Rollen
 *
 * Die Plattform hat je Modul einen eigenen Stand (E62): Meldung und Abgleich tragen dann `context: platform` und
 * keine Organisation; lokal liegt er unter {@see PLATFORM}. Die Sperre eines Kontos in einer Organisation sperrt seine
 * Plattformrollen nicht und umgekehrt.
 *
 * Neben Ident kann der lokale Teil weiterlaufen ({@see beside()}; Architektur KONZEPT-ROLLEN §8h, #442): Dann gibt es
 * den Stand je Quelle ({@see LOCAL}, {@see IDENT}), mit eigener Version, eigenem Abgleich und eigenem Alter. Rechte
 * aus beiden Quellen vereinigen sich nie; die Sperre eines Kontos oder des Moduls gilt dagegen immer aus beiden (MX13).
 *
 * Regeln: Eine Sperre wirkt ab Eingang, auch wenn die Versionsfolge eine Lücke hat (die Lücke macht den Stand
 * zusätzlich «veraltet», bis ein Abgleich sie schliesst). Der Stand geht nie zurück: ältere Meldungen und Antworten
 * werden verworfen (R39). Was nicht der Form entspricht, gibt nichts frei (R34). Einschalten mit
 * `eduksx.access_state.enabled`; Tabellen: `php artisan vendor:publish --tag=eduksx-access-state-migrations`.
 *
 * @experimental
 */
final class AccessState
{
    /** Art des S4-Ereignisses (`spec/v2/event`). */
    public const EVENT = 'ident.access.changed';

    /** Der Stand gilt als veraltet, wenn der letzte erfolgreiche Abgleich länger zurückliegt (Sekunden). */
    public const STALE_AFTER = 120;

    /** Zulässige Abweichung der Uhren in Sekunden. */
    public const CLOCK_SKEW = 60;

    /**
     * Sekunden, nach denen vorgemerkte Einträge gelöschter Konten und Organisationen wegfallen (E57): längste
     * Tokenlaufzeit plus Uhrenabweichung, damit eine Sperre nie vor dem letzten gültigen Token wegfällt.
     */
    public const PURGE_AFTER = RoleClaim::MAX_LIFETIME + self::CLOCK_SKEW;

    public const ACCOUNT = 'account';

    public const ASSIGNMENT = 'assignment';

    public const ROLE = 'role';

    public const GUEST_SESSION = 'guest_session';

    public const CONFIGURATION = 'configuration';

    public const MODULE = 'module';

    /**
     * Schlüssel, unter dem der Sperrstand der Plattform für dieses Modul liegt (E62): die Null-UUID an der Stelle der
     * Organisation. Keine Organisation trägt sie; von aussen wird sie als Organisation nie angenommen.
     */
    public const PLATFORM = PlatformClaim::STATE_KEY;

    /** Quelle des Stands und der Zuweisungen: dieses Modul (MX2, MX13). */
    public const LOCAL = 'local';

    /** Quelle des Stands und der Zuweisungen: Ident. */
    public const IDENT = 'ident';

    /** Umgebungen (`APP_ENV`), in denen der lokale Teil neben Ident schon läuft; jede andere gilt als Produktion (F108 j). */
    public const BESIDE_ENVIRONMENTS = ['local', 'dev', 'development', 'testing', 'test', 'staging'];

    public const KINDS = [self::ACCOUNT, self::ASSIGNMENT, self::ROLE, self::GUEST_SESSION, self::CONFIGURATION, self::MODULE];

    /** Wirkungen, die einen Zugriff verhindern. */
    public const BLOCKING = ['locked', 'revoked'];

    public const EFFECTS = ['locked', 'unlocked', 'revoked', 'replaced'];

    /** Ergebnis von applyEvent(): angewandt, lückenlos. */
    public const APPLIED = 'applied';

    /** Angewandt, aber die Versionsfolge hat eine Lücke: sofort abgleichen. */
    public const GAP = 'gap';

    /** Alt, doppelt oder für ein anderes Modul: nichts geändert. */
    public const IGNORED = 'ignored';

    /** Nicht lesbar: nichts übernommen, Stand als lückenhaft vermerkt, sofern die Organisation erkennbar ist. */
    public const INVALID = 'invalid';

    private const STATES = 'access_states';

    private const ENTRIES = 'access_state_entries';

    public static function enabled(): bool
    {
        return (bool) config('eduksx.access_state.enabled', false);
    }

    /**
     * Gelten lokale Zuweisungen und der lokale Stand? Ohne Ident im lokalen Betrieb, mit Ident nur neben ihm
     * ({@see beside()}). Der lokale Zustand gilt unmittelbar und veraltet nie. In Produktion gilt er nur, wenn er
     * eigens bestätigt ist (`eduksx.access_state.local_production`, E59).
     */
    public static function local(): bool
    {
        return self::localRequested() && (self::connected() ? ! self::besideRefused() : ! self::localUnconfirmed());
    }

    /**
     * Lokaler Betrieb ohne Ident ist in Produktion verlangt, aber nicht eigens bestätigt (E59): Die Zugriffsprüfung
     * verweigert alles, bis `local_production` gesetzt oder Ident angeschlossen ist. Schützt davor, dass eine vergessene
     * Adresse von Ident den Schutz vor einem veralteten Stand (R38) still aufhebt.
     */
    public static function localUnconfirmed(): bool
    {
        return self::localRequested() && ! self::connected() && self::unconfirmed();
    }

    /** Ist eine Adresse von Ident eingetragen? Dann führt Ident den Stand für Sitzungen über Ident. */
    public static function connected(): bool
    {
        $url = config('eduksx.access_state.ident_url');

        return is_string($url) && trim($url) !== '';
    }

    /** Gelten Zuweisungen aus Ident, allein oder neben den lokalen? */
    public static function ident(): bool
    {
        return self::connected() || ! self::localRequested();
    }

    /** Gelten lokale Zuweisungen neben Ident, je nach Sitzung (MX1 bis MX4)? */
    public static function beside(): bool
    {
        return self::connected() && self::local();
    }

    /**
     * Verlangt, aber abgelehnt: Ausserhalb der Entwicklungs- und Testumgebungen ({@see BESIDE_ENVIRONMENTS}) braucht der
     * lokale Teil neben Ident alle Voraussetzungen aus {@see besideProblems()}. Sitzungen über Ident bleiben.
     */
    public static function besideRefused(): bool
    {
        return self::localRequested() && self::connected() && ! app()->environment(self::BESIDE_ENVIRONMENTS) && self::besideProblems() !== [];
    }

    /**
     * Was für den lokalen Teil neben Ident im Betrieb noch fehlt (F108 j, M7). Prüft nur die Einrichtung: Fällt das
     * Ruheregister im Betrieb aus, bleibt der lokale Teil eingeschaltet und wirkt nur für Notfallkonten.
     *
     * @return list<string>
     */
    public static function besideProblems(): array
    {
        return array_values(array_filter([
            RestRegister::ready() ? null : 'Ruheregister mit eigenem Schlüssel und eigener Ablage ausserhalb des Speichers (EDUKSX_REST_REGISTER_KEY, EDUKSX_REST_REGISTER_PATH), begonnen mit eduksx:ruheregister --einrichten',
            RestRegister::backupDays() !== null ? null : 'Aufbewahrung der Sicherungen für das Kürzen des Ruheregisters (EDUKSX_REST_REGISTER_BACKUP_DAYS)',
            config('eduksx.ident_reconciliation.enabled') === true ? null : 'Bestandsabgleich mit Ident (EDUKSX_IDENT_RECONCILIATION)',
            config('eduksx.service_accounts.check_responsible') === true ? null : 'Prüfung der verantwortlichen Personen von Servicekonten (EDUKSX_SERVICE_ACCOUNTS_CHECK_RESPONSIBLE)',
            config('eduksx.access_state.local_production') === true ? null : 'Bestätigung des lokalen Betriebs in Produktion (EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION)',
        ]));
    }

    /** Quelle, wenn keine genannt ist: Ident, sobald es Zuweisungen führt, sonst dieses Modul. */
    public static function defaultSource(): string
    {
        return self::ident() ? self::IDENT : self::LOCAL;
    }

    /** Quelle, nach deren Stand dieser Claim geprüft wird. Gibt es nur eine, ist es diese. */
    public static function sourceOf(RoleClaim|PlatformClaim $claim): string
    {
        return self::beside() ? $claim->source : self::defaultSource();
    }

    private static function unconfirmed(): bool
    {
        return Module::isProduction() && ! (bool) config('eduksx.access_state.local_production', false);
    }

    private static function localRequested(): bool
    {
        // mit einer Adresse von Ident braucht es den eigenen Schalter: ein vergessenes `local` ändert dann nichts
        return (bool) config('eduksx.access_state.local', false)
            && (! self::connected() || config('eduksx.access_state.local_with_ident', false) === true);
    }

    /**
     * Meldung von Ident übernehmen (Daten des Ereignisses `ident.access.changed`).
     *
     * @param  array<array-key, mixed>  $data
     * @return self::APPLIED|self::GAP|self::IGNORED|self::INVALID
     */
    public static function applyEvent(array $data): string
    {
        if (! self::connected()) {
            // ohne Adresse von Ident gäbe es keinen Abgleich und keinen Weg, eine so entstandene Sperre aufzuheben (MX21)
            Log::warning('eduksx.access_state.event_not_applied', ['reason' => 'Keine Adresse von Ident eingetragen (EDUKSX_IDENT_URL).']);
            self::suspend();

            return self::IGNORED;
        }
        $organizationId = self::keyOf($data);
        if ($organizationId === self::PLATFORM && ! self::platformNeeded()) {
            return self::IGNORED;   // ein Modul ohne Rechte der Plattform führt ihren Stand nicht (Datenminimierung)
        }
        $version = $data['security_version'] ?? null;
        $changes = self::changes($data['changes'] ?? null);
        if ($organizationId === null || ! is_string($data['module'] ?? null) || ! is_int($version) || $version < 1 || $changes === null) {
            Log::warning('eduksx.access_state.invalid_event', ['organization_known' => $organizationId !== null]);
            if ($organizationId !== null) {
                DB::transaction(function () use ($organizationId): void {
                    self::lock($organizationId, self::IDENT);
                    self::markGap($organizationId, self::IDENT);
                });
            }

            return self::INVALID;
        }
        if ($data['module'] !== Module::key()) {
            return self::IGNORED;
        }

        return DB::transaction(function () use ($organizationId, $version, $changes): string {
            $state = self::lock($organizationId, self::IDENT);
            $known = $state['security_version'];
            if ($version <= $known) {
                return self::IGNORED;
            }
            foreach ($changes as $change) {
                self::put(self::IDENT, $organizationId, $change['kind'], $change['id'], $change['effect'], $version, null);
            }
            self::platformChanged($organizationId, $changes);
            self::releaseKept($organizationId, false);
            if ($version === $known + 1) {
                self::states($organizationId, self::IDENT)->update(['security_version' => $version, 'updated_at' => self::now()]);
                self::prune($organizationId, self::IDENT);

                return $state['gap'] ? self::GAP : self::APPLIED;
            }
            self::markGap($organizationId, self::IDENT);

            return self::GAP;
        });
    }

    /**
     * Antwort des Abgleichs übernehmen (`spec/v2/access-state`). false: Die Antwort ist älter als der lokale Stand oder
     * schliesst nicht an ihn an – dann den vollständigen Stand holen. Nur eine übernommene Antwort gilt als Abgleich.
     *
     * @throws InvalidSchemaData wenn die Antwort nicht der Form entspricht
     * @throws InvalidArgumentException wenn die Antwort für ein anderes Modul gilt
     */
    public static function applyState(mixed $state): bool
    {
        if (is_array($state) && is_array($state['released'] ?? null) && is_array($state['released']['roles'] ?? null)) {
            // als Array gelesen, sind leere Gruppen von leeren Listen nicht zu unterscheiden; das Schema verlangt Objekte
            $state['released']['roles'] = (object) array_map(fn (mixed $abilities): mixed => is_array($abilities) ? (object) $abilities : $abilities, $state['released']['roles']);
        }
        Schemas::assertValid('access-state', $state, 'v2');
        /** @var array{organization_id?: string, context?: string, module: string, security_version: int, configuration_version: string, generated_at: string, complete: bool, since?: int, released?: array{roles: array<string, array<string, string>>, assignable_roles?: list<string>}, entries: list<array{kind: string, effect: string, id: string, security_version: int, effective_at: string}>} $state */
        $state = json_decode((string) json_encode($state), true, flags: JSON_THROW_ON_ERROR);
        if ($state['module'] !== Module::key()) {
            throw new InvalidArgumentException("Sperrstand gilt für das Modul «{$state['module']}», nicht für dieses.");
        }
        $organizationId = self::keyOf($state);
        if ($organizationId === null) {
            throw new InvalidArgumentException('Sperrstand: Organisation und Kontext passen nicht zusammen.');
        }
        if ($organizationId === self::PLATFORM && ! self::platformNeeded()) {
            throw new InvalidArgumentException('Sperrstand: Dieses Modul kennt keine Rechte der Plattform und führt ihren Stand nicht.');
        }

        return DB::transaction(function () use ($organizationId, $state): bool {
            $known = self::lock($organizationId, self::IDENT)['security_version'];
            if ($state['security_version'] < $known || (! $state['complete'] && ($state['since'] ?? 0) > $known)) {
                return false;
            }
            // eine alte (zwischengespeicherte) oder vordatierte Antwort gilt nicht als Abgleich
            $age = self::now()->getTimestamp() - CarbonImmutable::parse($state['generated_at'])->getTimestamp();
            if ($age > self::STALE_AFTER || $age < -self::CLOCK_SKEW) {
                return false;
            }
            if ($state['complete']) {
                // was eine Meldung schon mit höherer Version gebracht hat, kennt diese Antwort noch nicht: es bleibt
                self::entries($organizationId, self::IDENT)->where('security_version', '<=', $state['security_version'])->delete();
            }
            foreach ($state['entries'] as $entry) {
                self::put(self::IDENT, $organizationId, $entry['kind'], $entry['id'], $entry['effect'], $entry['security_version'], CarbonImmutable::parse($entry['effective_at'])->utc());
            }
            // nur was seit dem letzten lückenlosen Stand dazukam: der volle Stand nennt auch alte Entzüge
            self::platformChanged($organizationId, array_values(array_filter($state['entries'], fn (array $entry): bool => $entry['security_version'] > $known)));
            self::releaseKept($organizationId, $state['complete']);
            $now = self::now();
            self::states($organizationId, self::IDENT)->update(['security_version' => $state['security_version'], 'updated_at' => $now]);
            // hat eine Meldung schon eine neuere Freigabe gebracht, bleibt deren Version; der frühere Stand wird nicht wieder gültig
            if (! self::entries($organizationId, self::IDENT)->where('kind', self::CONFIGURATION)->where('security_version', '>', $state['security_version'])->exists()) {
                self::states($organizationId, self::IDENT)->update(['configuration_version' => $state['configuration_version']]);
                self::keepReleased($organizationId, $state['configuration_version'], isset($state['released']) ? $state['released']['roles'] + (($state['released']['assignable_roles'] ?? []) === [] ? [] : [AssignableRoles::RELEASED => $state['released']['assignable_roles']]) : null);
            }
            // kennt der lokale Stand schon Neueres als diese Antwort, bleibt die Lücke offen (R39)
            if (self::entries($organizationId, self::IDENT)->where('security_version', '>', $state['security_version'])->exists()) {
                self::markGap($organizationId, self::IDENT);

                return false;
            }
            self::states($organizationId, self::IDENT)->update(['synced_at' => $now, 'gap_at' => null]);
            self::prune($organizationId, self::IDENT);

            return true;
        });
    }

    /**
     * Lokaler Betrieb ohne Ident: Sperre, Entzug oder Aufhebung unmittelbar schreiben. Gibt die neue Sicherheitsversion
     * zurück. Für den Stand der Plattform {@see PLATFORM} nennen; das gilt nur, wenn das Modul Rechte der Plattform kennt.
     */
    public static function record(string $organizationId, string $kind, string $effect, string $id): int
    {
        if (! self::local()) {
            throw new LogicException('Sperrstand: record() gilt nur, wo lokale Zuweisungen gelten; sonst führt Ident den Stand.');
        }
        $change = self::changes([['kind' => $kind, 'effect' => $effect, 'id' => $id]]);
        if (! Str::isUuid($organizationId) || $change === null || (strtolower($organizationId) === self::PLATFORM && ! self::platformNeeded())) {
            throw new InvalidArgumentException('Sperrstand: Organisation, Art, Wirkung oder ID ungültig.');
        }
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $change): int {
            $version = self::lock($organizationId, self::LOCAL)['security_version'] + 1;
            $now = self::now();
            self::put(self::LOCAL, $organizationId, $change[0]['kind'], $change[0]['id'], $change[0]['effect'], $version, $now);
            self::platformChanged($organizationId, array_values(array_filter($change, fn (array $one): bool => $one['kind'] === self::ACCOUNT)));
            if ($change[0]['effect'] === 'unlocked') {   // auch die Sperre unklarer Herkunft, eine belegte aus Ident bleibt
                self::entries($organizationId, self::LOCAL)->where('kind', $change[0]['kind'])->where('entry_id', $change[0]['id'])->where('kept_from', $change[0]['id'])->delete();
            }
            $update = ['security_version' => $version, 'synced_at' => $now, 'updated_at' => $now];
            if ($change[0]['kind'] === self::CONFIGURATION) {
                $update['configuration_version'] = $change[0]['id'];
            }
            self::states($organizationId, self::LOCAL)->update($update);
            self::prune($organizationId, self::LOCAL);

            return $version;
        });
    }

    /**
     * Organisation in den Abgleich aufnehmen (z. B. bei der ersten Anmeldung in dieser Organisation). Ohne Abgleich
     * bleibt ihr Stand veraltet.
     */
    public static function track(string $organizationId): void
    {
        if (! Str::isUuid($organizationId) || strtolower($organizationId) === self::PLATFORM) {
            throw new InvalidArgumentException('Sperrstand: Organisation ungültig.');
        }
        DB::transaction(fn () => self::lock(strtolower($organizationId), self::IDENT));
        IdentTransitions::seen(strtolower($organizationId));
    }

    /**
     * Organisationen mit einem Stand dieser Quelle (ohne Angabe {@see defaultSource()}; mit Ident die Organisationen im
     * Abgleich), ohne den Stand der Plattform ({@see platformNeeded()}).
     *
     * @return list<string>
     */
    public static function organizations(?string $source = null): array
    {
        return array_values(array_map(strval(...), DB::table(self::STATES)->where('source', $source ?? self::defaultSource())->whereNull('purge_at')->where('organization_id', '<>', self::PLATFORM)->orderBy('organization_id')->pluck('organization_id')->all()));
    }

    /**
     * Gibt es für diese Organisation einen Stand dieser Quelle?
     *
     * @internal
     */
    public static function known(string $organizationId, string $source): bool
    {
        return self::states($organizationId, $source)->whereNull('purge_at')->exists();
    }

    /**
     * Belegt der Stand, dass Ident diese Organisation kennt: aktuell abgeglichen oder mit Sperren von dort?
     *
     * @internal
     */
    public static function provenByIdent(string $organizationId): bool
    {
        return self::known($organizationId, self::IDENT)
            && (! self::isStale($organizationId, self::IDENT) || self::entries(strtolower($organizationId), self::IDENT)->whereIn('effect', self::BLOCKING)->exists());
    }

    /**
     * Stand aus Ident verwerfen, der nie zu einer Organisation von Ident gehört hat ({@see provenByIdent()}).
     *
     * @internal
     */
    public static function disown(string $organizationId): void
    {
        $organizationId = strtolower($organizationId);
        if ($organizationId !== self::PLATFORM && ! self::provenByIdent($organizationId)) {
            self::entries($organizationId, self::IDENT)->delete();
            self::states($organizationId, self::IDENT)->delete();
        }
    }

    /**
     * Braucht das Modul den Sperrstand der Plattform (E62)? Ja, sobald sein Manifest Rechte im Plattformkontext kennt
     * (Modus `platform` oder `hybrid`). Dann gleicht `eduksx:zugriffsstand` auch {@see PLATFORM} ab.
     */
    public static function platformNeeded(): bool
    {
        return in_array(config('eduksx.access.mode'), ['platform', 'hybrid'], true);
    }

    /**
     * Abgleich mit Ident für eine Organisation (E52) oder, mit {@see PLATFORM}, für die Plattform (E62): holt die Änderungen seit der bekannten Sicherheitsversion und,
     * wenn sie nicht anschliessen, eine Lücke offen ist oder `$complete` gesetzt ist (täglich, E57), den vollständigen
     * Stand. false: nicht gelungen – der
     * Stand veraltet dann von selbst (R38), es wird nichts freigegeben. Im lokalen Betrieb gibt es keinen Abgleich.
     */
    public static function sync(string $organizationId, bool $complete = false): bool
    {
        if (! self::ident() || ! Str::isUuid($organizationId) || (strtolower($organizationId) === self::PLATFORM && ! self::platformNeeded())) {
            return false;
        }
        $organizationId = strtolower($organizationId);
        try {
            $state = (array) self::states($organizationId, self::IDENT)->first(['security_version', 'synced_at', 'gap_at']);
            $partial = ! $complete && is_string($state['synced_at'] ?? null) && ($state['gap_at'] ?? null) === null;
            if (($partial && self::applyState(self::fetch($organizationId, (int) ($state['security_version'] ?? 0)))) || self::applyState(self::fetch($organizationId))) {
                if (self::released($organizationId) !== null) {
                    return true;
                }
                Log::warning('eduksx.access_state.sync_failed', ['reason' => 'Freigegebener Stand der Rechte fehlt: Rollen aus Ident geben bis zum nächsten Abgleich kein Recht.']);

                return false;   // die Sperren gelten schon; der nächste Lauf verlangt den Stand erneut
            }
            Log::warning('eduksx.access_state.sync_failed', ['reason' => 'Antwort älter als der lokale Stand oder nicht aktuell.']);

            return false;
        } catch (Throwable $e) {
            // nur die Meldungen des eigenen Clients sind frei von IDs; alles andere (z. B. Datenbankfehler) nur als Art
            Log::warning('eduksx.access_state.sync_failed', ['reason' => $e instanceof IdentAccessFailed ? $e->getMessage() : class_basename($e)]);

            return false;
        }
    }

    /**
     * Stand bei Ident abrufen. Den freigegebenen Stand der Rechte verlangt der Core nur, wenn er zur gemeldeten Version
     * noch keinen kennt (Architektur KONZEPT-ROLLEN §8k FS3). Misslingt nur der Abruf mit dem Stand, holt er die Sperren
     * ohne ihn.
     *
     * @return array<string, mixed>
     */
    private static function fetch(string $organizationId, ?int $since = null): array
    {
        $get = fn (bool $released): array => $organizationId === self::PLATFORM
            ? IdentAccessClient::platformState($since, $released) : IdentAccessClient::state($organizationId, $since, $released);
        if (self::released($organizationId) === null) {
            try {
                return $get(true);
            } catch (IdentAccessFailed) {
                return $get(false);
            }
        }
        $state = $get(false);
        if ($state['configuration_version'] === self::configurationVersion($organizationId, self::IDENT)) {
            return $state;
        }
        try {
            return $get(true);
        } catch (IdentAccessFailed) {
            return $state;
        }
    }

    /**
     * Freigegebener Stand der Rechte zur Version des jüngsten Abgleichs mit Ident (Architektur KONZEPT-ROLLEN §8k FS5):
     * Modulrolle → Recht → Fingerabdruck, dazu unter {@see AssignableRoles::RELEASED} die im Modul vergebbaren Rollen; leer heisst «nichts ist freigegeben». null: kein Stand zu dieser Version bekannt
     * oder `$version` (aus dem Token) ist eine andere; dann gibt keine Modulrolle aus Ident ein Recht.
     *
     * @internal
     *
     * @return array<string, array<array-key, string>>|null
     */
    public static function released(string $organizationId, ?string $version = null): ?array
    {
        $row = (array) self::states($organizationId, self::IDENT)->first([self::STATES.'.configuration_version', self::STATES.'.released', self::STATES.'.released_version']);
        $known = $row['configuration_version'] ?? null;
        if (! is_string($known) || ($row['released_version'] ?? null) !== $known || ($version !== null && $version !== $known)) {
            return null;
        }
        $released = is_string($row['released'] ?? null) ? json_decode($row['released'], true) : null;

        /** @var array<string, array<array-key, string>>|null */
        return is_array($released) ? $released : null;
    }

    /**
     * Freigegebenen Stand zur eben übernommenen Version halten; ohne Angabe bleibt der gehaltene, wenn er zu dieser
     * Version gehört, sonst wird er gelöscht (FS5, FS10). Nachweis im Sicherheitsprotokoll mit Version und Fingerabdruck,
     * ohne Personen; lässt er sich nicht schreiben, gilt der Stand nicht.
     *
     * @param  array<string, array<array-key, string>>|null  $roles  Modulrollen, dazu unter {@see AssignableRoles::RELEASED} die vergebbaren (VM19)
     */
    private static function keepReleased(string $organizationId, string $version, ?array $roles): void
    {
        $row = self::states($organizationId, self::IDENT);
        if ($roles === null) {
            $row->where(fn (Builder $query) => $query->whereNull('released_version')->orWhere('released_version', '<>', $version))
                ->update(['released' => null, 'released_version' => null]);

            return;
        }
        ksort($roles);
        array_walk($roles, function (array &$abilities): void {
            array_is_list($abilities) ? sort($abilities) : ksort($abilities);
        });
        $json = json_encode($roles, JSON_THROW_ON_ERROR);
        $known = (array) (clone $row)->first([self::STATES.'.released', self::STATES.'.released_version']);
        if (($known['released'] ?? null) === $json && ($known['released_version'] ?? null) === $version) {
            return;
        }
        try {
            DB::transaction(function () use ($row, $organizationId, $version, $json): void {
                (clone $row)->update(['released' => $json, 'released_version' => $version]);
                if (SecurityLog::installed()) {
                    SecurityLog::step('access.released_rights.applied', null, 'ok', $organizationId === self::PLATFORM ? null : $organizationId,
                        ['context' => $organizationId === self::PLATFORM ? 'platform' : 'organization', 'configuration_version' => $version, 'fingerprint' => hash('sha256', $json)], null, Actor::system());
                }
            });
        } catch (Throwable $e) {
            $row->update(['released' => null, 'released_version' => null]);
            Log::warning('eduksx.access_state.released_not_kept', ['reason' => class_basename($e)]);
        }
    }

    /**
     * Die Adresse von Ident ist ausgetragen: den bisherigen Stand aus Ident als unterbrochen vermerken (MX21). Bestehende
     * Sperren gelten weiter. Nach dem Wiedereintragen gelten Rollen aus Ident erst, wenn der vollständige Abgleich
     * gelungen ist ({@see awaiting()}). Einmal je Unterbruch im Sicherheitsprotokoll.
     *
     * @internal
     */
    public static function suspend(): void
    {
        if (self::connected()) {
            return;
        }
        $now = self::now();
        $count = DB::table(self::STATES)->where(self::STATES.'.source', self::IDENT)->whereNull('purge_at')
            ->where(fn (Builder $query) => $query->whereNotNull('synced_at')->orWhereNull('gap_at'))
            ->update(['synced_at' => null, 'gap_at' => $now, 'updated_at' => $now]);
        if ($count > 0 && SecurityLog::installed()) {
            SecurityLog::step('access.ident.disconnected', null, 'ok', null, ['states' => $count], null, Actor::system());
        }
    }

    /**
     * Wartet dieser Stand aus Ident nach einem Unterbruch auf den ersten vollständigen Abgleich?
     *
     * @internal
     */
    public static function awaiting(string $organizationId): bool
    {
        return self::states($organizationId, self::IDENT)->whereNull('synced_at')->whereNotNull('gap_at')->exists();
    }

    /**
     * Anzahl der Stände aus Ident, die nach einem Unterbruch noch auf den Abgleich warten. Solange melden sich verknüpfte
     * Konten auch lokal nicht an (MX21). Eine Organisation, die Ident nicht mehr führt ({@see IdentTransitions::release()}),
     * zählt nicht: Ihr Abgleich gelänge nie.
     *
     * @internal
     */
    public static function awaitingCount(): int
    {
        return self::enabled() && self::connected() ? DB::table(self::STATES)->where(self::STATES.'.source', self::IDENT)->whereNull('purge_at')->whereNull('synced_at')->whereNotNull('gap_at')
            ->when(! self::platformNeeded(), fn (Builder $query) => $query->where('organization_id', '<>', self::PLATFORM))
            ->whereNotIn('organization_id', IdentTransitions::released())->count() : 0;
    }

    /** Letzte lückenlos bekannte Sicherheitsversion der Quelle; null, solange es keinen Stand gibt. */
    public static function securityVersion(string $organizationId, ?string $source = null): ?int
    {
        $version = self::states($organizationId, $source)->value('security_version');

        return is_numeric($version) ? (int) $version : null;
    }

    /** Freigegebene Version der Berechtigungskonfiguration laut letztem Stand (R30). */
    public static function configurationVersion(string $organizationId, ?string $source = null): ?string
    {
        $version = self::states($organizationId, $source)->value('configuration_version');

        return is_string($version) ? $version : null;
    }

    /**
     * Veraltet (R38): kein Stand, keine bekannte Konfigurationsversion (E56), letzter erfolgreicher Abgleich älter als
     * 2 Minuten oder eine offene Lücke in der Versionsfolge. Dann privilegierte und besonders schützenswerte Rechte, Notfallzugriff und Vergabe von Rechten
     * verweigern; übrige Rechte bleiben bis zum Ablauf des Tokens nutzbar. Der lokale Stand veraltet nie.
     */
    public static function isStale(string $organizationId, ?string $source = null): bool
    {
        if (($source ?? self::defaultSource()) === self::LOCAL && self::local()) {
            return false;
        }
        $state = (array) self::states($organizationId, self::IDENT)->first(['synced_at', 'gap_at', 'configuration_version']);
        if (($state['gap_at'] ?? null) !== null || ! is_string($state['synced_at'] ?? null) || ($state['configuration_version'] ?? null) === null) {
            return true;
        }

        $synced = CarbonImmutable::parse($state['synced_at'], 'UTC');

        return $synced->lessThan(self::now()->subSeconds(self::STALE_AFTER)) || $synced->greaterThan(self::now()->addSeconds(self::CLOCK_SKEW));
    }

    /**
     * Bekannte Sperre oder bekannter Entzug? Gilt immer, auch bei veraltetem Stand. Die Sperre eines Kontos oder des
     * Moduls zählt aus beiden Quellen, beim Konto auch unter der Kennung der verknüpften Seite (MX13). Mit `$source`
     * zählt nur diese Quelle: für Rollen und Zuweisungen und dort, wo eine Sperre gesetzt oder aufgehoben wird. Ein
     * Notfallkonto sperrt nur der lokale Stand (MX10).
     */
    public static function isBlocked(string $organizationId, string $kind, string $id, ?string $source = null): bool
    {
        $only = $source ?? ($kind === self::ACCOUNT && LocalStanding::isEmergency($id) ? self::LOCAL : null);

        return DB::table(self::ENTRIES)
            ->whereIn('organization_id', $only === null && in_array($kind, [self::ACCOUNT, self::MODULE], true) ? IdentTransitions::sameOrganization($organizationId) : [strtolower($organizationId)])
            ->when($only !== null, fn (Builder $query) => $query->where(self::ENTRIES.'.source', $only))
            ->where('kind', $kind)
            ->whereIn('entry_id', $kind === self::ACCOUNT ? LocalStanding::references($id) : [$id])
            ->whereIn('effect', self::BLOCKING)
            ->exists();
    }

    /**
     * Beim Lösen einer Verknüpfung: Was Ident für diese Kennung sperrt, gilt danach unter dem Konto im Modul weiter
     * (MX13). Sonst wäre die Sperre keinem Konto mehr zuzuordnen. Gibt die betroffenen Organisationen zurück.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function keepLocks(string $subject, string $account): array
    {
        $organizations = array_values(array_map(strval(...), DB::table(self::ENTRIES)->where('source', self::IDENT)->where('kind', self::ACCOUNT)
            ->where('entry_id', $subject)->whereIn('effect', self::BLOCKING)->whereNull('purge_at')->pluck('organization_id')->all()));
        foreach ($organizations as $organizationId) {
            DB::transaction(function () use ($organizationId, $subject, $account): void {
                $version = self::lock($organizationId, self::LOCAL)['security_version'] + 1;
                self::put(self::LOCAL, $organizationId, self::ACCOUNT, $account, 'locked', $version, self::now(), $subject);   // neben einer eigenen Sperre
                self::states($organizationId, self::LOCAL)->update(['security_version' => $version, 'updated_at' => self::now()]);
                self::logLock('access.account.lock_kept', $organizationId, $account);
            });
        }

        return $organizations;
    }

    /**
     * Hier im Modul eigens gesperrt, also nicht nur als Kopie einer Sperre aus Ident ({@see keepLocks()})?
     *
     * @internal
     *
     * @param  bool  $orUnclear  auch Sperren, deren Herkunft nicht (mehr) belegt ist ({@see releaseKept()}): Sie lassen sich
     *                           hier aufheben, eine belegte Sperre aus Ident nicht
     */
    public static function isLockedHere(string $organizationId, string $kind, string $id, bool $orUnclear = false): bool
    {
        return self::entries(strtolower($organizationId), self::LOCAL)->where('kind', $kind)->where('entry_id', $id)
            ->whereIn('effect', self::BLOCKING)->whereIn('kept_from', $orUnclear ? ['', $id] : [''])->exists();
    }

    /**
     * Stammt eine Sperre, die {@see lift()} aufheben würde, aus Ident? Dann braucht es eine zweite Person (MX21).
     *
     * @internal
     */
    public static function liftsIdentLock(string $organizationId, string $kind, string $id): bool
    {
        return self::entries(strtolower($organizationId), self::LOCAL)->where('kind', $kind)->where('entry_id', $id)->where('kept_from', '<>', '')->whereIn('effect', self::BLOCKING)->exists()
            || self::left(strtolower($organizationId), $kind, $id)->exists();
    }

    /** Sperren aus Ident, die nach dem Austragen der Adresse stehen geblieben sind; mit Adresse keine, die hebt nur Ident auf. */
    private static function left(string $organizationId, string $kind, string $id): Builder
    {
        return self::entries($organizationId, self::IDENT)->where('kind', $kind)->whereIn('effect', self::BLOCKING)
            ->whereIn('entry_id', self::connected() || ! in_array($kind, [self::ACCOUNT, self::MODULE], true) ? [] : ($kind === self::ACCOUNT ? LocalStanding::references($id) : [$id]));
    }

    /**
     * Letzter Weg auf dem Server (`eduksx:sperre-aufheben`): eine im Modul gespeicherte Sperre von Konto oder Modul samt
     * Kopien aufheben, auch wenn der lokale Teil aus ist. Die ID gilt zeichengenau. Ist eine Adresse von Ident eingetragen,
     * hebt nur Ident seine Sperren auf; ohne sie auch dieser Weg ({@see liftsIdentLock()}, MX21). false: Es gibt keine.
     *
     * @internal
     */
    public static function lift(string $organizationId, string $kind, string $id): bool
    {
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $kind, $id): bool {
            $copies = in_array($kind, [self::ACCOUNT, self::MODULE], true)
                ? self::entries($organizationId, self::LOCAL)->where('kind', $kind)->where('entry_id', $id)->whereIn('effect', self::BLOCKING)->pluck('kept_from')->all() : [];
            foreach ($copies as $keptFrom) {
                self::unlockHere($organizationId, $kind, $id, (string) $keptFrom);
            }
            $left = self::left($organizationId, $kind, $id)->delete();   // nur die Kopie: Sperrt Ident noch, bringt der nächste Abgleich sie zurück

            return $copies !== [] || $left > 0;
        });
    }

    /**
     * Kopien von Sperren aus Ident aufheben, sobald Ident die Sperre aufhebt. Fehlt sie im vollständigen Stand, ist das
     * nur ein Beleg, solange das Konto wieder mit dieser Kennung verknüpft ist; sonst kann Ident das Konto auch gelöscht
     * haben. Dann bleibt die Sperre, ihre Herkunft gilt als unklar (`kept_from` nennt die eigene Kennung, wie nach der
     * Migration), und sie lässt sich im Modul aufheben.
     */
    private static function releaseKept(string $organizationId, bool $complete): void
    {
        foreach (self::entries($organizationId, self::LOCAL)->where('kept_from', '<>', '')->whereIn('effect', self::BLOCKING)->get(['kind', 'entry_id', 'kept_from']) as $row) {
            [$kind, $id, $from] = [(string) $row->kind, (string) $row->entry_id, (string) $row->kept_from];
            $effect = self::entries($organizationId, self::IDENT)->where('kind', $kind)->where('entry_id', $from)->value('effect');
            if ($effect === 'unlocked' || ($effect === null && $complete && $from !== $id && in_array($from, IdentAccounts::of($id)['subjects'], true))) {
                self::unlockHere($organizationId, $kind, $id, $from);
                if ($kind === self::ACCOUNT) {
                    self::logLock('access.account.lock_released', $organizationId, $id);
                }
            } elseif ($effect === null && $complete && $from !== $id) {
                self::makeUnclear(self::entries($organizationId, self::LOCAL)->where('kind', $kind)->where('entry_id', $id)->where('kept_from', $from), $organizationId, $kind, $id);
            }
        }
    }

    /** Kopie behalten, aber ohne die Kennung aus Ident. */
    private static function makeUnclear(Builder $copy, string $organizationId, string $kind, string $id): void
    {
        self::entries($organizationId, self::LOCAL)->where('kind', $kind)->where('entry_id', $id)->where('kept_from', $id)->where('effect', 'unlocked')->delete();
        $exists = self::entries($organizationId, self::LOCAL)->where('kind', $kind)->where('entry_id', $id)->where('kept_from', $id)->exists();
        $exists ? $copy->delete() : $copy->update(['kept_from' => $id, 'updated_at' => self::now()]);
    }

    /** Lokalen Eintrag aufheben; der Aufrufer protokolliert. */
    private static function unlockHere(string $organizationId, string $kind, string $id, string $keptFrom): void
    {
        $version = self::lock($organizationId, self::LOCAL)['security_version'] + 1;
        self::put(self::LOCAL, $organizationId, $kind, $id, 'unlocked', $version, self::now(), $keptFrom);
        self::states($organizationId, self::LOCAL)->update(['security_version' => $version, 'updated_at' => self::now()]);
        self::prune($organizationId, self::LOCAL);
    }

    /** Kopie einer Sperre aus Ident: nur das Konto im Modul, nie die Kennung aus Ident (MX16). */
    private static function logLock(string $action, string $organizationId, string $account): void
    {
        if (SecurityLog::installed()) {
            SecurityLog::step($action, ['type' => 'account', 'id' => $account], 'ok', $organizationId === self::PLATFORM ? null : $organizationId,
                ['source' => self::IDENT], null, Actor::system());
        }
    }

    /**
     * Einträge des Claims, die jetzt gelten und nicht gesperrt sind. Leer, wenn das Konto, das Modul oder die
     * Gastsitzung (`sid`) gesperrt ist oder die Version im Claim nicht der bekannten Konfigurationsversion entspricht (E56);
     * sonst ohne Einträge, deren Zuweisung, Quellrolle (lokal auch eine Rolle darüber) oder (bei einer Delegation)
     * Quellzuweisung gesperrt oder entzogen ist.
     *
     * @return list<ClaimEntry>
     */
    public static function allowed(RoleClaim $claim): array
    {
        // Modulrollen einer Zusatzrolle zählen nur auf deren eigenem Weg (E133)
        $entries = SupplementaryRoles::withoutDetours(ReleasedRights::manifest(), $claim->entriesAt(self::now()));
        $source = self::sourceOf($claim);
        if ($entries === [] || ! self::versionMatches($claim) || ($source === self::IDENT && self::awaiting($claim->organizationId))) {
            return [];
        }
        $blocked = self::blocked($claim->organizationId, $source);
        if ($blocked === []) {
            return $entries;
        }
        if (self::accountBlocked($blocked, $claim->subject) || isset($blocked[self::MODULE.' '.Module::key()])
            || ($claim->sessionId !== null && isset($blocked[self::GUEST_SESSION.' '.$claim->sessionId]))) {
            return [];
        }

        // lokal: Die Sperre einer Rolle gilt auch für die Rollen darunter. Ist die zugewiesene Rolle selbst oder eine Rolle
        // darüber gesperrt, fallen auch ihre geerbten Einträge weg. Mit Ident gilt, was Ident im Sperrstand nennt.
        $assigned = [];
        $parents = [];
        $roleLocks = $source === self::LOCAL && array_filter(array_keys($blocked), fn (string $key): bool => str_starts_with($key, self::ROLE.' ')) !== [];
        if ($roleLocks) {
            $assigned = Assignments::functionRoles($claim->organizationId, array_map(fn (ClaimEntry $entry): string => $entry->assignment, $entries));
            $parents = CustomRoles::parents($claim->organizationId);
        }

        return array_values(array_filter($entries, function (ClaimEntry $entry) use ($blocked, $assigned, $parents, $roleLocks): bool {
            if ($roleLocks && (self::chainBlocked($blocked, $entry->sourceRole, $parents)
                || (isset($assigned[$entry->assignment]) && self::chainBlocked($blocked, $assigned[$entry->assignment], $parents)))) {
                return false;
            }

            return ! isset($blocked[self::ASSIGNMENT.' '.$entry->assignment]) && ! isset($blocked[self::ROLE.' '.$entry->sourceRole])
                && ($entry->delegatedFrom === null || ! isset($blocked[self::ASSIGNMENT.' '.$entry->delegatedFrom]));
        }));
    }

    /**
     * Ist die Rolle selbst oder eine Rolle ihrer Elternkette gesperrt («Lebenszyklus einer Rolle»)? Eigene Rollen der
     * Organisation folgen ihrer Elternkette ({@see CustomRoles}).
     *
     * @param  array<string, true>  $blocked
     * @param  array<string, string>  $parents  eigene Rollen der Organisation → Elternrolle
     */
    private static function chainBlocked(array $blocked, string $role, array $parents): bool
    {
        foreach (CustomRole::sources($role, $parents) as $source) {
            if (isset($blocked[self::ROLE.' '.$source])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Einträge des Claims der Plattform, die jetzt gelten und im Sperrstand der Plattform nicht gesperrt sind (E62).
     * Leer, wenn das Konto, das Modul oder die Gastsitzung gesperrt ist oder die Version im Claim nicht der bekannten
     * Konfigurationsversion der Plattform entspricht (E56); sonst ohne Einträge, deren Zuweisung oder Modulrolle
     * gesperrt oder entzogen ist. Sperren aus einer Organisation zählen hier nicht.
     *
     * @return list<PlatformEntry>
     */
    public static function allowedPlatform(PlatformClaim $claim): array
    {
        $entries = $claim->entriesAt(self::now());
        $source = self::sourceOf($claim);
        $known = self::configurationVersion(self::PLATFORM, $source);
        if ($entries === [] || ($known !== null && $known !== $claim->version) || ($source === self::IDENT && self::awaiting(self::PLATFORM))) {
            return [];
        }
        $blocked = self::blocked(self::PLATFORM, $source, $source === self::LOCAL && LocalStanding::isEmergency($claim->subject));
        if (self::accountBlocked($blocked, $claim->subject) || isset($blocked[self::MODULE.' '.Module::key()])
            || ($claim->sessionId !== null && isset($blocked[self::GUEST_SESSION.' '.$claim->sessionId]))) {
            return [];
        }

        $operator = PlatformAssignments::operatorRole();

        return array_values(array_filter($entries, fn (PlatformEntry $entry): bool => ! isset($blocked[self::ASSIGNMENT.' '.$entry->assignment])
            && ! isset($blocked[self::ROLE.' '.$entry->role])
            // Ident kennt die frühere lokale Rolle nicht: Die Funktionstrennung prüft das Modul beim Zugriff (PP5, PE8)
            && ! ($source === self::IDENT && $entry->role === $operator && PlatformAudit::auditedRecently($claim->subject))));
    }

    /**
     * Bekannte Sperren und Entzüge als Menge «Art ID»: alle der Quelle, von der anderen nur Konten und Modul (MX13).
     *
     * @param  bool  $only  nur die Quelle selbst (Notfallkonto, MX10)
     * @return array<string, true>
     */
    private static function blocked(string $key, string $source, bool $only = false): array
    {
        $blocked = [];
        $rows = DB::table(self::ENTRIES)
            ->where(fn (Builder $query) => $query->where(fn (Builder $own) => $own->where('organization_id', $key)->where(self::ENTRIES.'.source', $source))
                ->when(! $only, fn (Builder $both) => $both->orWhere(fn (Builder $any) => $any->whereIn('organization_id', IdentTransitions::sameOrganization($key))->whereIn('kind', [self::ACCOUNT, self::MODULE]))))
            ->whereIn('kind', [self::ACCOUNT, self::MODULE, self::ASSIGNMENT, self::ROLE, self::GUEST_SESSION])
            ->whereIn('effect', self::BLOCKING)
            ->get(['kind', 'entry_id']);
        foreach ($rows as $row) {
            $row = (array) $row;
            $blocked[$row['kind'].' '.$row['entry_id']] = true;
        }

        return $blocked;
    }

    /**
     * Ist das Konto unter seiner eigenen oder einer verknüpften Kennung gesperrt?
     *
     * @param  array<string, true>  $blocked
     */
    private static function accountBlocked(array $blocked, string $subject): bool
    {
        if (isset($blocked[self::ACCOUNT.' '.$subject])) {
            return true;
        }
        if (array_filter(array_keys($blocked), fn (string $key): bool => str_starts_with($key, self::ACCOUNT.' ')) === []) {
            return false;
        }
        foreach (LocalStanding::references($subject) as $reference) {
            if (isset($blocked[self::ACCOUNT.' '.$reference])) {
                return true;
            }
        }

        return false;
    }

    /** Zeile des Stands einer Quelle. Spalte mit Tabellenname: Fehlt sie, scheitert die Abfrage auch auf SQLite, statt Sperren zu übersehen. */
    private static function states(string $organizationId, ?string $source): Builder
    {
        return DB::table(self::STATES)->where('organization_id', strtolower($organizationId))->where(self::STATES.'.source', $source ?? self::defaultSource());
    }

    /** Einträge des Stands einer Quelle. */
    private static function entries(string $organizationId, string $source): Builder
    {
        return DB::table(self::ENTRIES)->where('organization_id', $organizationId)->where(self::ENTRIES.'.source', $source);
    }

    /**
     * Schlüssel des Stands aus Meldung oder Antwort: die Organisation oder, mit `context: platform` und ohne
     * Organisation, {@see PLATFORM}. null, wenn beides nicht zusammenpasst oder die Organisation fehlt.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function keyOf(array $data): ?string
    {
        $context = $data['context'] ?? 'organization';
        $organizationId = $data['organization_id'] ?? null;
        if ($context === 'platform') {
            return $organizationId === null ? self::PLATFORM : null;
        }
        if ($context !== 'organization' || ! is_string($organizationId) || ! Str::isUuid($organizationId) || strtolower($organizationId) === self::PLATFORM) {
            return null;
        }

        return strtolower($organizationId);
    }

    /**
     * Entspricht die Version im Claim der bekannten Konfigurationsversion (E56, R29)? Bei einer Abweichung gilt das
     * Token nicht mehr; der Client holt ein neues. Ohne bekannte Version gibt es nichts zu vergleichen – dann ist der
     * Stand veraltet (`isStale()`), ausser im lokalen Betrieb.
     */
    public static function versionMatches(RoleClaim $claim): bool
    {
        $known = self::configurationVersion($claim->organizationId, self::sourceOf($claim));

        return $known === null || $known === $claim->version;
    }

    /**
     * Ident meldet ein Konto als gelöscht (`ident.user.deleted`): seine Einträge in allen Organisationen zur Löschung
     * vormerken (E57). Gibt die Anzahl zurück.
     */
    public static function forgetAccount(string $subject): int
    {
        // Kopien am Konto im Modul bleiben gesperrt, aber ohne die Kennung aus Ident
        foreach (DB::table(self::ENTRIES)->where('kind', self::ACCOUNT)->where('kept_from', $subject)->where('entry_id', '<>', $subject)->get(['id', 'organization_id', 'entry_id']) as $row) {
            self::makeUnclear(DB::table(self::ENTRIES)->where('id', $row->id), (string) $row->organization_id, self::ACCOUNT, (string) $row->entry_id);
        }

        return DB::table(self::ENTRIES)->where('kind', self::ACCOUNT)->where('entry_id', $subject)->whereNull('purge_at')
            ->update(['purge_at' => self::now()->addSeconds(self::PURGE_AFTER)]);
    }

    /**
     * Ident meldet eine Organisation als gelöscht (`ident.organization.deleted`): ihren ganzen Stand zur Löschung
     * vormerken (E57); sie fällt aus dem Abgleich.
     */
    public static function forgetOrganization(string $organizationId): void
    {
        if (strtolower($organizationId) === self::PLATFORM) {
            return;
        }
        IdentTransitions::hold($organizationId);   // ohne festgehaltenen Beginn wirkten lokale Rollen danach von selbst wieder
        $at = self::now()->addSeconds(self::PURGE_AFTER);
        DB::table(self::STATES)->where('organization_id', strtolower($organizationId))->whereNull('purge_at')->update(['purge_at' => $at]);
        DB::table(self::ENTRIES)->where('organization_id', strtolower($organizationId))->whereNull('purge_at')->update(['purge_at' => $at]);
    }

    /**
     * Vorgemerktes löschen, dessen Frist abgelaufen ist (E57); dazu den Stand der Plattform, wenn das Modul keine
     * Rechte der Plattform (mehr) kennt. Gibt die Anzahl gelöschter Zeilen zurück.
     */
    public static function purge(): int
    {
        $now = self::now();
        $platform = self::platformNeeded() ? 0 : DB::table(self::ENTRIES)->where('organization_id', self::PLATFORM)->delete() + DB::table(self::STATES)->where('organization_id', self::PLATFORM)->delete();

        return $platform + DB::table(self::ENTRIES)->where('purge_at', '<=', $now)->delete() + DB::table(self::STATES)->where('purge_at', '<=', $now)->delete();
    }

    /**
     * Nicht mehr Gebrauchtes löschen (E57): aufgehobene Sperren und abgelöste Konfigurationsversionen, sobald die
     * lückenlos bekannte Sicherheitsversion sie erreicht hat. Ältere Meldungen dazu werden ohnehin verworfen.
     */
    private static function prune(string $organizationId, string $source): void
    {
        $state = (array) self::states($organizationId, $source)->first(['security_version', 'configuration_version']);
        $current = is_string($state['configuration_version'] ?? null) ? $state['configuration_version'] : '';
        self::entries($organizationId, $source)
            ->where('security_version', '<=', (int) ($state['security_version'] ?? 0))
            ->where(fn (Builder $query) => $query->where('effect', 'unlocked')->orWhere(fn (Builder $inner) => $inner->where('kind', self::CONFIGURATION)->where('entry_id', '<>', $current)))
            ->delete();
    }

    /**
     * @return list<array{kind: string, effect: string, id: string}>|null null = nicht lesbar
     */
    private static function changes(mixed $changes): ?array
    {
        if (! is_array($changes) || $changes === [] || ! array_is_list($changes)) {
            return null;
        }
        $out = [];
        foreach ($changes as $change) {
            $kind = is_array($change) ? ($change['kind'] ?? null) : null;
            $effect = is_array($change) ? ($change['effect'] ?? null) : null;
            $id = is_array($change) ? ($change['id'] ?? null) : null;
            if (! is_string($kind) || ! is_string($effect) || ! is_string($id)
                || ! in_array($kind, self::KINDS, true) || ! in_array($effect, self::EFFECTS, true)
                || ($kind === self::CONFIGURATION) !== ($effect === 'replaced')
                || $id === '' || strlen($id) > 255 || preg_match('/[@\s]/', $id) === 1) {
                return null;
            }
            $out[] = ['kind' => $kind, 'effect' => $effect, 'id' => $id];
        }

        return $out;
    }

    /**
     * Zeile der Organisation für diese Transaktion sperren, damit Schritte der Vergabe nacheinander laufen.
     *
     * @internal
     */
    public static function hold(string $organizationId, string $source = self::LOCAL): void
    {
        self::lock(strtolower($organizationId), $source);
    }

    /**
     * Neue Meldungen zur Plattform: Bestätigungen vor dem Wechsel zu Ident verfallen sofort (KONZEPT-ROLLEN §8p PE3). Eine Aufhebung
     * zählt auch, denn vorher war gesperrt.
     *
     * @param  list<array{kind: string, id: string, ...}>  $changes
     */
    private static function platformChanged(string $organizationId, array $changes): void
    {
        if ($organizationId === self::PLATFORM && $changes !== []) {
            PlatformRelease::withdrawn($changes);
        }
    }

    /**
     * Zeile der Organisation sperren; legt sie an, wenn sie fehlt. Nur in einer Transaktion.
     *
     * @return array{security_version: int, gap: bool}
     */
    private static function lock(string $organizationId, string $source): array
    {
        $now = self::now();
        DB::table(self::STATES)->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'source' => $source, 'organization_id' => $organizationId, 'security_version' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $row = (array) self::states($organizationId, $source)->lockForUpdate()->first(['security_version', 'gap_at']);

        return ['security_version' => (int) ($row['security_version'] ?? 0), 'gap' => ($row['gap_at'] ?? null) !== null];
    }

    private static function markGap(string $organizationId, string $source): void
    {
        $now = self::now();
        self::states($organizationId, $source)->whereNull('gap_at')->update(['gap_at' => $now, 'updated_at' => $now]);
    }

    /** Eintrag schreiben, wenn er neuer ist als der bekannte: Je ID gilt die Änderung mit der höchsten Version. */
    private static function put(string $source, string $organizationId, string $kind, string $id, string $effect, int $version, ?CarbonImmutable $effectiveAt, string $keptFrom = ''): void
    {
        $now = self::now();
        $key = ['source' => $source, 'organization_id' => $organizationId, 'kind' => $kind, 'entry_id' => $id, 'kept_from' => $keptFrom];
        $known = DB::table(self::ENTRIES)->where($key)->value('security_version');
        if ($known === null) {
            DB::table(self::ENTRIES)->insert($key + [
                'id' => (string) Str::uuid7(), 'effect' => $effect, 'security_version' => $version, 'effective_at' => $effectiveAt, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } elseif (is_numeric($known) && $version > (int) $known) {
            DB::table(self::ENTRIES)->where($key)->update(['effect' => $effect, 'security_version' => $version, 'effective_at' => $effectiveAt, 'updated_at' => $now]);
        }
        if ($kind === self::CONFIGURATION && ($known === null || (is_numeric($known) && $version > (int) $known))) {
            self::states($organizationId, $source)->update(['configuration_version' => $id, 'updated_at' => $now]);
        }
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }
}
