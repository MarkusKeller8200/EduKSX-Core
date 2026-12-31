<?php

namespace EduKSX\Core\Service;

use Closure;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Module;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

/**
 * Servicekonten als gemeinsamer Baustein (#51, KONZEPT-ADMIN AD16), herausgelöst aus dem Glossary
 * (`App\Access\Service\ServiceAccountManager`, #47): einzige Stelle, die Servicekonten und Token ändert und prüft.
 *
 * - Token: Präfix `<modul>_sa_` (API-Standard C1) und 40 zufällige Zeichen, nur einmal angezeigt, gespeichert als
 *   SHA-256-Hash, höchstens 365 Tage gültig, einzeln widerrufbar. Kein Login, keine Sitzung.
 * - Scopes nur aus der Liste des Moduls (`eduksx.service_accounts.scopes`, sonst `manifest.scopes_offered`) und nur
 *   innerhalb der eigenen Rechte: Wer einen Scope vergibt, braucht ein Recht mit diesem Scope (Abilities::scopeFor)
 *   bzw. das Recht aus `scope_abilities`.
 * - Anlegen mit dem Recht `ability` (falls gesetzt); verwalten die verantwortliche Person oder wer `manage_all_ability`
 *   hat. Ein Konto kann einer Organisation gehören (`organization_id`); wer sie verwaltet, entscheidet das Modul über
 *   `manageUsing()`.
 * - Wechsel ohne Unterbruch (#163): `rotateToken()` stellt ein Nachfolge-Token aus; das alte gilt noch für die
 *   Übergangszeit (Vorgabe 24 Stunden, höchstens 7 Tage) und läuft dann ab. `expiringTokens()` nennt, was bald abläuft.
 * - Verantwortliche Person (MX15, #442): {@see ServiceResponsibles} prüft ihren Zugang; ein Wechsel geht über
 *   `proposeResponsible()` und `acceptResponsibility()`.
 * - Das Modul kann Personen von Tokens ausschliessen (`denyTokensUsing()`, z. B. Testpersonen des Registry-Testmodus).
 * - Jede Änderung und jeder abgewiesene Zugriff mit bekanntem Token steht im Protokoll `service_account_audit`.
 * - Eigene Modellklassen des Moduls (#291) über `eduksx.service_accounts.models` (Unterklassen der Core-Modelle, z. B.
 *   für eigenen Änderungsverlauf und Beziehungen); alte Scope-Namen (`legacy_scopes`) werden transitiv aufgelöst,
 *   `stored_aliases` speichert bisherige Namen mit (Rücksprung auf die Vorversion).
 *
 * Tabellen: php artisan vendor:publish --tag=eduksx-service-account-migrations
 *
 * @experimental
 */
final class ServiceAccounts
{
    public const MAX_DAYS = 365;

    /** Längste Zeit in Stunden, in der beim Wechsel altes und neues Token nebeneinander gelten */
    public const MAX_OVERLAP_HOURS = 168;

    /** @var (Closure(Authenticatable): ?string)|null Grund, warum diese Person keine Tokens erhält, sonst null */
    private static ?Closure $denyTokens = null;

    /** @var (Closure(Authenticatable, ServiceAccount): bool)|null zusätzliche Verwaltungsrechte (z. B. Organisation) */
    private static ?Closure $manage = null;

    /** Personen von Servicekonten und Tokens ausschliessen; die Closure gibt den Grund zurück oder null. */
    public static function denyTokensUsing(?Closure $callback): void
    {
        self::$denyTokens = $callback;
    }

    /** Zusätzlich verwalten dürfen (z. B. Organisations-Admins für Konten ihrer Organisation). */
    public static function manageUsing(?Closure $callback): void
    {
        self::$manage = $callback;
    }

    /**
     * Modellklasse des Kontos: `eduksx.service_accounts.models.account`, sonst ServiceAccount.
     *
     * @return class-string<ServiceAccount>
     */
    public static function accountModel(): string
    {
        return self::model('account', ServiceAccount::class);
    }

    /** @return class-string<ServiceAccountToken> */
    public static function tokenModel(): string
    {
        return self::model('token', ServiceAccountToken::class);
    }

    /** @return class-string<ServiceAccountAudit> */
    public static function auditModel(): string
    {
        return self::model('audit', ServiceAccountAudit::class);
    }

    /**
     * Eigene Klasse des Moduls (#291) muss vom Core-Modell erben: Regeln, Felder und Tabellen bleiben dieselben.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $base
     * @return class-string<T>
     */
    private static function model(string $key, string $base): string
    {
        $class = config('eduksx.service_accounts.models.'.$key);
        if ($class === null || $class === '' || $class === $base) {
            return $base;
        }
        if (! is_string($class) || ! is_a($class, $base, true)) {
            throw new LogicException("eduksx.service_accounts.models.{$key} muss eine Unterklasse von {$base} sein.");
        }

        /** @var class-string<T> $class */
        return $class;
    }

    /** Präfix der Tokens: `<modul>_sa_`. */
    public static function prefix(): string
    {
        return Module::tokenPrefix('sa');
    }

    /** @return array<string, string> Scope → Bezeichnung */
    public static function scopes(): array
    {
        $configured = (array) config('eduksx.service_accounts.scopes', []);
        if ($configured !== []) {
            $out = [];
            foreach ($configured as $scope => $label) {
                $out[(string) $scope] = (string) $label;
            }

            return $out;
        }
        $offered = (array) config('eduksx.manifest.scopes_offered', []);

        return array_combine(array_map('strval', $offered), array_map('strval', $offered));
    }

    /**
     * Scopes inklusive der neuen Namen für gespeicherte alte (`legacy_scopes`, z. B. Glossary «propose»). Transitiv bis
     * zum Fixpunkt (#291: `propose` → `proposals.create` → `proposals.write`); Zyklen in der Konfiguration enden, weil
     * jeder Name nur einmal aufgenommen wird.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public static function expand(array $scopes): array
    {
        $legacy = self::legacy();
        $out = [];
        $queue = array_map('strval', $scopes);
        while ($queue !== []) {
            $scope = array_shift($queue);
            if (! in_array($scope, $out, true)) {
                $out[] = $scope;
                array_push($queue, ...array_map('strval', (array) ($legacy[$scope] ?? [])));
            }
        }

        return $out;
    }

    /**
     * Alte Scope-Namen (`legacy_scopes`). Ein angebotener Scope darf kein Schlüssel sein: Sonst erhielten alle Konten mit
     * diesem Scope weitere Rechte, ohne dass jemand sie vergeben hat (#291, Auflage privacy-reviewer).
     *
     * @return array<string, list<string>>
     */
    private static function legacy(): array
    {
        $out = [];
        foreach ((array) config('eduksx.service_accounts.legacy_scopes', []) as $old => $new) {
            $out[(string) $old] = array_values(array_map('strval', (array) $new));
        }
        $offered = array_intersect(array_keys($out), array_keys(self::scopes()));
        if ($offered !== []) {
            throw new LogicException('eduksx.service_accounts.legacy_scopes: angebotene Scopes sind keine alten Namen: '.implode(', ', $offered).'.');
        }

        return $out;
    }

    /**
     * Für die Anzeige: nur die heutigen Namen.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public static function current(array $scopes): array
    {
        return array_values(array_intersect(array_keys(self::scopes()), self::expand($scopes)));
    }

    /**
     * Servicekonten, die $user sehen und verwalten darf.
     *
     * @return Builder<ServiceAccount>
     */
    public function visibleFor(Authenticatable $user): Builder
    {
        $query = self::accountModel()::query();
        if ($this->allows($user, config('eduksx.service_accounts.manage_all_ability'))) {
            return $query;
        }
        $manage = self::$manage;
        $ids = $manage !== null
            ? self::accountModel()::query()->whereNotNull('organization_id')->get()->filter(fn (ServiceAccount $a): bool => (bool) $manage($user, $a))->modelKeys()
            : [];

        return $query->where(function (Builder $q) use ($user, $ids): void {
            $q->where('responsible_user_id', (string) $user->getAuthIdentifier());
            if ($ids !== []) {
                $q->orWhereIn('id', $ids);
            }
        });
    }

    public function canManage(Authenticatable $user, ServiceAccount $account): bool
    {
        return $this->allows($user, config('eduksx.service_accounts.ability'))
            && ($this->allows($user, config('eduksx.service_accounts.manage_all_ability'), false)
                || $account->responsible_user_id === (string) $user->getAuthIdentifier()
                || (self::$manage !== null && (bool) (self::$manage)($user, $account)));
    }

    /** @param  list<string>  $scopes */
    public function create(Authenticatable $actor, string $name, string $purpose, array $scopes, ?string $organizationId = null): ServiceAccount
    {
        $scopes = $this->normalize($scopes);
        $details = ['name' => $name, 'scopes' => $scopes];
        try {
            if (! $this->allows($actor, config('eduksx.service_accounts.ability'))) {
                throw new ServiceAccountDenied('Dafür fehlt das Recht, Servicekonten zu verwalten.');
            }
            $this->denyPerson($actor);
            $this->requireScopes($actor, $scopes);
            ServiceResponsibles::assertPresent((string) $actor->getAuthIdentifier(), $organizationId);
        } catch (ServiceAccountDenied $e) {
            $this->log($actor, null, null, 'service.created', ['reason' => $e->getMessage()] + $details, 'denied');

            throw $e;
        }

        $account = self::accountModel()::query()->create([
            'name' => $name, 'purpose' => $purpose, 'responsible_user_id' => (string) $actor->getAuthIdentifier(),
            'status' => 'active', 'scopes' => self::stored($scopes), 'organization_id' => $organizationId,
        ]);
        $this->log($actor, $account, null, 'service.created', $details);

        return $account;
    }

    /**
     * Neues Token; der Klartext wird nur hier zurückgegeben.
     *
     * @return array{token: ServiceAccountToken, plain: string}
     */
    public function createToken(Authenticatable $actor, ServiceAccount $account, string $name, int $days): array
    {
        $details = ['name' => $name, 'days' => $days];
        try {
            self::checkResponsible($account);

            // Sperre wie beim Wechsel der verantwortlichen Person: Kein Token entsteht neben deren Widerruf
            return DB::transaction(function () use ($actor, $account, $name, $days, $details): array {
                $locked = self::accountModel()::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
                $this->requireManage($actor, $locked);
                $this->denyPerson($actor);
                if (! $locked->isActive()) {
                    throw new ServiceAccountDenied('Das Servicekonto ist gesperrt.');
                }
                self::denyResting($locked);
                if ($days < 1 || $days > self::MAX_DAYS) {
                    throw new ServiceAccountDenied('Gültigkeit 1 bis '.self::MAX_DAYS.' Tage.');
                }
                $this->log($actor, $locked, null, 'token.created', $details);

                return $this->issue($locked, $name, $days);
            });
        } catch (ServiceAccountDenied $e) {
            $this->log($actor, $account, null, 'token.created', ['reason' => $e->getMessage()] + $details, 'denied');

            throw $e;
        }
    }

    /** @return array{token: ServiceAccountToken, plain: string} */
    private function issue(ServiceAccount $account, string $name, int $days): array
    {
        $plain = self::prefix().Str::random(40);
        $token = $account->tokens()->create([
            // Anfang des zufälligen Teils zum Wiedererkennen (Anzeige mit Präfix)
            'name' => $name, 'token_hash' => hash('sha256', $plain), 'prefix' => substr($plain, strlen(self::prefix()), 8),
            'expires_at' => now()->addDays($days),
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    /**
     * Token wechseln ohne Unterbruch (#163): stellt ein Nachfolge-Token mit demselben Namen aus und kürzt die Gültigkeit
     * des alten auf die Übergangszeit. In dieser Zeit gelten beide; danach läuft das alte ab. Ein widerrufenes oder
     * abgelaufenes Token kann nicht gewechselt werden (dafür ein neues ausstellen), ein bereits gewechseltes auch nicht.
     * Bei Verdacht auf Missbrauch nicht wechseln, sondern widerrufen (`revokeToken()`) oder Übergangszeit 0 wählen.
     *
     * @return array{token: ServiceAccountToken, plain: string, previous: ServiceAccountToken}
     */
    public function rotateToken(Authenticatable $actor, ServiceAccountToken $token, int $days, int $overlapHours = 24): array
    {
        $account = $token->account;
        $details = ['days' => $days, 'overlap_hours' => $overlapHours];
        try {
            self::checkResponsible($account);

            // Prüfen, Ausstellen, Kürzen und Protokoll gehören zusammen; die Sperre verhindert zwei Nachfolger
            return DB::transaction(function () use ($actor, $token, $days, $overlapHours, $details): array {
                // zuerst das Konto sperren, wie beim Ausstellen und beim Wechsel der verantwortlichen Person
                self::accountModel()::query()->whereKey($token->account->getKey())->lockForUpdate()->first();
                // frisch laden: Zustand von Token und Konto, wie er jetzt in der Datenbank steht
                $locked = self::tokenModel()::query()->whereKey($token->getKey())->lockForUpdate()->firstOrFail();
                $account = $locked->account;
                $this->requireManage($actor, $account);
                $this->denyPerson($actor);
                if (! $account->isActive()) {
                    throw new ServiceAccountDenied('Das Servicekonto ist gesperrt.');
                }
                self::denyResting($account);
                if (! $locked->isUsable()) {
                    throw new ServiceAccountDenied('Das Token ist widerrufen oder abgelaufen; bitte ein neues ausstellen.');
                }
                if ($this->rotatedTokenIds()->where('token_id', $locked->id)->exists()) {
                    throw new ServiceAccountDenied('Das Token wurde bereits gewechselt; bitte das Nachfolge-Token wechseln.');
                }
                if ($days < 1 || $days > self::MAX_DAYS) {
                    throw new ServiceAccountDenied('Gültigkeit 1 bis '.self::MAX_DAYS.' Tage.');
                }
                if ($overlapHours < 0 || $overlapHours > self::MAX_OVERLAP_HOURS) {
                    throw new ServiceAccountDenied('Übergangszeit 0 bis '.self::MAX_OVERLAP_HOURS.' Stunden.');
                }

                $new = $this->issue($account, $locked->name, $days);
                // das alte Token nie verlängern: es gilt höchstens noch die Übergangszeit
                $until = now()->addHours($overlapHours);
                if ($locked->expires_at->gt($until)) {
                    $locked->forceFill(['expires_at' => $until])->save();
                }
                $this->log($actor, $account, $locked, 'token.rotated', $details + ['successor_id' => $new['token']->id]);
                $token->refresh();

                return $new + ['previous' => $token];
            });
        } catch (ServiceAccountDenied $e) {
            $this->log($actor, $account, $token, 'token.rotated', ['reason' => $e->getMessage()] + $details, 'denied');

            throw $e;
        }
    }

    /**
     * Gültige Tokens aktiver Konten, die in den nächsten $days Tagen ablaufen (für Hinweise an die Verantwortlichen).
     * Bereits gewechselte Tokens in der Übergangszeit fehlen: ihr Nachfolger besteht schon. Systemabfrage über alle
     * Konten ohne Rechteprüfung, also nur für Zeitplan und Hinweise; für Listen in der Oberfläche `visibleFor()` nutzen.
     *
     * @return Builder<ServiceAccountToken>
     */
    public function expiringTokens(int $days = 30): Builder
    {
        return self::tokenModel()::query()
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays($days))
            ->whereHas('account', fn (Builder $q) => $q->where('status', 'active'))
            ->whereNotIn('id', $this->rotatedTokenIds()->select('token_id'))
            ->orderBy('expires_at');
    }

    /**
     * Tokens mit einem gelungenen Wechsel laut Protokoll (das Protokoll wird nur angefügt, nie geändert).
     *
     * @return Builder<ServiceAccountAudit>
     */
    private function rotatedTokenIds(): Builder
    {
        return self::auditModel()::query()->where('action', 'token.rotated')->where('result', 'ok')->whereNotNull('token_id');
    }

    public function revokeToken(Authenticatable $actor, ServiceAccountToken $token): void
    {
        $account = $token->account;
        $this->guard($actor, $account, $token, 'token.revoked', fn () => $this->requireManage($actor, $account));
        if ($token->revoked_at === null) {
            $token->forceFill(['revoked_at' => now()])->save();
        }
    }

    /**
     * Scopes eines bestehenden Kontos ändern: Token bleiben gültig und erhalten die neuen Rechte. Neu hinzukommende
     * Scopes werden gegen die eigenen Rechte geprüft, Entfernen geht immer.
     *
     * @param  list<string>  $scopes
     */
    public function updateScopes(Authenticatable $actor, ServiceAccount $account, array $scopes): void
    {
        $scopes = $this->normalize($scopes);
        // vor dem Protokoll: ein Konfigurationsfehler darf keinen Eintrag «ok» ohne Speichern hinterlassen
        $stored = self::stored($scopes);
        $old = self::current($account->scopes);
        $this->guard($actor, $account, null, 'service.scopes', function () use ($actor, $account, $scopes, $old): void {
            $this->requireManage($actor, $account);
            $this->requireScopes($actor, array_values(array_diff($scopes, $old)));
        }, ['old' => $old, 'new' => $scopes]);
        $account->forceFill(['scopes' => $stored])->save();
    }

    public function setStatus(Authenticatable $actor, ServiceAccount $account, bool $active): void
    {
        $this->guard($actor, $account, null, $active ? 'service.enabled' : 'service.disabled', function () use ($actor, $account, $active): void {
            $this->requireManage($actor, $account);
            if ($active) {
                ServiceResponsibles::assertPresent($account->responsible_user_id, $account->organization_id);
            }
        });
        $account->forceFill(['status' => $active ? 'active' : 'disabled', ...($active && ServiceResponsibles::enabled() ? ['responsible_lost_at' => null] : [])])->save();
    }

    /**
     * Neue verantwortliche Person vorschlagen (MX15): nie sich selbst, nur eine Person mit wirksamem Zugang, nie ein
     * Notfallkonto. Wirksam wird der Wechsel erst, wenn sie ihn in ihrer eigenen Sitzung annimmt
     * ({@see acceptResponsibility()}); erst dort lassen sich ihre Rechte prüfen. Braucht die Migration
     * `add_responsible_person_check_to_service_accounts`.
     */
    public function proposeResponsible(Authenticatable $actor, ServiceAccount $account, Authenticatable $person): void
    {
        $this->propose($actor, $account, $person, false);
    }

    /**
     * Stellvertretung vorschlagen (MX15 c, #560): Ist sie wirksam, ruht das Servicekonto bei einer vorübergehenden Sperre der
     * verantwortlichen Person nicht. Regeln und Annahme wie bei {@see proposeResponsible()}; die Tokens bleiben gültig. Es gibt höchstens
     * einen offenen Vorschlag, der neue ersetzt den alten. Braucht die Migration `add_temporary_lock_to_service_accounts`.
     */
    public function proposeDeputy(Authenticatable $actor, ServiceAccount $account, Authenticatable $person): void
    {
        $this->propose($actor, $account, $person, true);
    }

    /** Stellvertretung beenden: eine berechtigte Person oder die Stellvertretung selbst. */
    public function removeDeputy(Authenticatable $actor, ServiceAccount $account): void
    {
        if (! self::hasDeputy($account)) {
            throw new ServiceAccountDenied('Für die Stellvertretung fehlt die Migration der Servicekonten.');
        }
        $deputy = $account->refresh()->deputy_user_id;
        $this->guard($actor, $account, null, 'service.deputy_removed', function () use ($actor, $account, $deputy): void {
            if ($deputy === null || $deputy !== (string) $actor->getAuthIdentifier()) {
                $this->requireManage($actor, $account);
            }
        }, ['person' => $deputy]);
        $account->forceFill(['deputy_user_id' => null])->save();
    }

    private function propose(Authenticatable $actor, ServiceAccount $account, Authenticatable $person, bool $deputy): void
    {
        $id = (string) $person->getAuthIdentifier();
        $this->guard($actor, $account, null, $deputy ? 'service.deputy_proposed' : 'service.responsible_proposed', function () use ($actor, $account, $person, $id, $deputy): void {
            $this->requireManage($actor, $account);
            if ($id === (string) $actor->getAuthIdentifier()) {
                throw new ServiceAccountDenied('Niemand schlägt sich selbst als verantwortliche Person vor.');
            }
            if ($deputy && ! self::hasDeputy($account)) {
                throw new ServiceAccountDenied('Für die Stellvertretung fehlt die Migration der Servicekonten.');
            }
            if ($deputy && $id === $account->responsible_user_id) {
                throw new ServiceAccountDenied('Die Stellvertretung ist eine andere Person als die verantwortliche.');
            }
            if (ServiceResponsibles::standing($id, $account->organization_id) !== ServiceResponsibles::PRESENT) {
                throw new ServiceAccountDenied('Diese Person hat keinen wirksamen Zugang oder ist ein Notfallkonto.');
            }
            $this->denyPerson($person);
        }, ['person' => $id]);
        $account->refresh()->forceFill(['responsible_proposed_id' => $id, 'responsible_proposed_at' => now()->startOfSecond(), ...(self::hasDeputy($account) ? ['responsible_proposed_as_deputy' => $deputy] : [])])->save();
    }

    /**
     * Verantwortung annehmen: nur die vorgeschlagene Person, innert {@see ServiceResponsibles::PROPOSAL_DAYS} Tagen und nur
     * mit dem Recht, Servicekonten zu verwalten, und eigenen Rechten für alle Scopes des Kontos. Alle bisherigen Tokens
     * sind danach widerrufen, weil die frühere Person sie kennen kann; die Frist endet. Ein gesperrtes Servicekonto
     * bleibt gesperrt, bis eine berechtigte Person es einschaltet ({@see setStatus()}).
     *
     * Gilt der Vorschlag der Stellvertretung ({@see proposeDeputy()}), übernimmt die Person nur diese: Tokens und Frist bleiben.
     */
    public function acceptResponsibility(Authenticatable $person, ServiceAccount $account): void
    {
        $id = (string) $person->getAuthIdentifier();
        $action = 'service.responsible_accepted';
        try {
            DB::transaction(function () use ($person, $account, $id, &$action): void {
                $locked = self::accountModel()::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
                $deputy = self::hasDeputy($locked) && $locked->responsible_proposed_as_deputy;
                $action = $deputy ? 'service.deputy_accepted' : $action;
                if ($locked->responsible_proposed_id !== $id || $locked->responsible_proposed_at === null
                    || $locked->responsible_proposed_at->addDays(ServiceResponsibles::PROPOSAL_DAYS)->isPast()) {
                    throw new ServiceAccountDenied('Für dieses Servicekonto liegt kein gültiger Vorschlag für Sie vor.');
                }
                if (! $this->allows($person, config('eduksx.service_accounts.ability'))) {
                    throw new ServiceAccountDenied('Dafür fehlt das Recht, Servicekonten zu verwalten.');
                }
                $this->denyPerson($person);
                if (ServiceResponsibles::standing($id, $locked->organization_id) !== ServiceResponsibles::PRESENT) {
                    throw new ServiceAccountDenied('Ihr Konto hat keinen wirksamen Zugang.');
                }
                $this->requireScopes($person, self::current($locked->scopes));
                $done = ['responsible_proposed_id' => null, 'responsible_proposed_at' => null, ...(self::hasDeputy($locked) ? ['responsible_proposed_as_deputy' => false] : [])];
                if ($deputy) {
                    $locked->forceFill(['deputy_user_id' => $id, ...$done])->save();
                    $this->log($person, $locked, null, $action, []);

                    return;
                }
                $previous = $locked->responsible_user_id;
                $revoked = $locked->tokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $locked->forceFill(['responsible_user_id' => $id, 'responsible_lost_at' => null, ...$done,
                    // Sperren der früheren Person zählen nicht mehr; wer selbst Stellvertretung war, ist es nicht länger
                    ...(self::hasDeputy($locked) ? ['responsible_locked_since' => null, 'responsible_lock_ended_at' => null, 'rests_since' => null, ...($locked->deputy_user_id === $id ? ['deputy_user_id' => null] : [])] : [])])->save();
                $this->log($person, $locked, null, 'service.responsible_accepted', ['previous' => $previous, 'tokens_revoked' => $revoked]);
            });
        } catch (ServiceAccountDenied $e) {
            $this->log($person, $account, null, $action, ['reason' => $e->getMessage()], 'denied');

            throw $e;
        }
        $account->refresh();
    }

    /**
     * Token aus «Authorization: Bearer …» prüfen. Gibt das Token nur zurück, wenn es gültig ist, das Konto aktiv ist
     * und (falls angegeben) den Scope hat; sonst null (ein bekanntes, aber ungültiges Token wird protokolliert).
     */
    public function authenticate(?string $plain, ?string $scope = null): ?ServiceAccountToken
    {
        $token = $this->find($plain);
        if ($token === null) {
            return null;
        }
        $reason = match (true) {
            $token->revoked_at !== null => 'widerrufen',
            ! $token->expires_at->isFuture() => 'abgelaufen',
            ! ServiceResponsibles::permits($token->account) => $token->account->isActive() ? 'Konto ruht' : 'Konto gesperrt',
            $scope !== null && ! $token->account->hasScope($scope) => "Scope «{$scope}» fehlt",
            default => null,
        };
        if ($reason !== null) {
            $this->log(null, $token->account, $token, 'token.used', ['scope' => $scope, 'reason' => $reason], 'denied');

            return null;
        }
        // Zeitpunkt höchstens einmal pro Minute schreiben
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        return $token;
    }

    /** Gültiges Token, dem nur der Scope fehlt (→ 403 statt 401)? Ohne Protokoll und ohne «zuletzt genutzt». */
    public function lacksScope(?string $plain, string $scope): bool
    {
        $token = $this->find($plain);

        return $token !== null && $token->isUsable() && $token->account->isActive() && ! (ServiceResponsibles::enabled() && $token->account->isResting()) && ! $token->account->hasScope($scope);
    }

    /**
     * Nutzung eines Tokens protokollieren (z. B. ein Sync-Lauf).
     *
     * @param  array<mixed>  $details
     */
    public function logUse(ServiceAccountToken $token, string $action, array $details, string $result = 'ok'): void
    {
        $this->log(null, $token->account, $token, $action, $details, $result);
    }

    // ---------- Regeln ----------

    /** Migration `add_temporary_lock_to_service_accounts` ausgeführt? */
    private static function hasDeputy(ServiceAccount $account): bool
    {
        return array_key_exists('deputy_user_id', $account->getAttributes()) || Schema::hasColumn($account->getTable(), 'deputy_user_id');   // frisch angelegt: Attribut fehlt noch
    }

    /** Ein ruhendes Servicekonto erhält kein neues Token (MX15 b); es läuft von selbst weiter. */
    private static function denyResting(ServiceAccount $account): void
    {
        if (ServiceResponsibles::enabled() && $account->isResting()) {
            throw new ServiceAccountDenied('Das Servicekonto ruht, bis die verantwortliche Person nicht mehr gesperrt ist.');
        }
    }

    /** Sperre der verantwortlichen Person vor der Transaktion prüfen: Mit einer Absage darin ginge sonst auch die Sperre verloren. */
    private static function checkResponsible(ServiceAccount $account): void
    {
        $current = self::accountModel()::query()->whereKey($account->getKey())->first();
        if ($current !== null) {
            ServiceResponsibles::permits($current);
        }
    }

    private function find(?string $plain): ?ServiceAccountToken
    {
        if ($plain === null || ! $this->hasKnownPrefix($plain)) {
            return null;
        }

        return self::tokenModel()::query()->where('token_hash', hash('sha256', $plain))->with('account')->first();
    }

    private function hasKnownPrefix(string $plain): bool
    {
        foreach ([self::prefix(), ...array_map('strval', (array) config('eduksx.service_accounts.legacy_prefixes', []))] as $prefix) {
            if ($prefix !== '' && str_starts_with($plain, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Eingabe beim Anlegen und Ändern: alte Scope-Namen in die heutigen umsetzen (transitiv, nur Namen am Ende der Kette,
     * weil ein angebotener Scope nie ein alter Name ist), unbekannte für die Prüfung behalten: Ein Ziel, das nicht
     * angeboten wird, weist `requireScopes()` als unbekannt ab (das Glossary liess es bisher still weg).
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    private function normalize(array $scopes): array
    {
        $legacy = self::legacy();
        $out = [];
        foreach ($scopes as $scope) {
            $scope = (string) $scope;
            array_push($out, ...(array_key_exists($scope, $legacy)
                ? array_filter(self::expand([$scope]), fn (string $s): bool => ! array_key_exists($s, $legacy))
                : [$scope]));
        }

        return array_values(array_unique($out));
    }

    /**
     * Zum Speichern (#291): neben den heutigen Namen auch die bisherigen aus `stored_aliases` (neuer Name → alter Name)
     * ablegen, damit eine Vorversion nach einem Rücksprung das Konto weiter versteht. Angezeigt wird nur der heutige Name
     * (`current()`). Mitgespeichert wird nur ein echter alter Name: kein angebotener Scope, über `legacy_scopes` auf den
     * heutigen Namen abgebildet und ohne weitere Rechte als dieser. Sonst ist die Konfiguration falsch (LogicException),
     * damit ein Alias nie mehr Rechte gibt als das Konto erhalten hat.
     *
     * @param  list<string>  $scopes  bereits geprüfte heutige Namen
     * @return list<string>
     */
    private static function stored(array $scopes): array
    {
        $aliases = (array) config('eduksx.service_accounts.stored_aliases', []);
        $offered = self::scopes();
        $out = $scopes;
        foreach ($scopes as $scope) {
            foreach (array_map('strval', (array) ($aliases[$scope] ?? [])) as $alias) {
                if ($alias === '' || in_array($alias, $out, true)) {
                    continue;
                }
                $grants = self::expand([$alias]);
                if (isset($offered[$alias]) || ! in_array($scope, $grants, true)
                    || array_diff($grants, [$alias], self::expand([$scope])) !== []) {
                    throw new LogicException("eduksx.service_accounts.stored_aliases: «{$alias}» ist kein alter Name von «{$scope}».");
                }
                $out[] = $alias;
            }
        }

        return $out;
    }

    private function allows(Authenticatable $user, mixed $ability, bool $whenUnset = true): bool
    {
        if (! is_string($ability) || $ability === '') {
            return $whenUnset;
        }

        return Gate::forUser($user)->allows($ability);
    }

    private function denyPerson(Authenticatable $actor): void
    {
        $reason = self::$denyTokens !== null ? (self::$denyTokens)($actor) : null;
        if (is_string($reason) && $reason !== '') {
            throw new ServiceAccountDenied($reason);
        }
    }

    private function requireManage(Authenticatable $actor, ServiceAccount $account): void
    {
        if (! $this->canManage($actor, $account)) {
            throw new ServiceAccountDenied('Dieses Servicekonto verwaltet die verantwortliche Person oder ein Admin.');
        }
    }

    /** @param  list<string>  $scopes */
    private function requireScopes(Authenticatable $actor, array $scopes): void
    {
        $offered = self::scopes();
        $explicit = (array) config('eduksx.service_accounts.scope_abilities', []);
        foreach ($scopes as $scope) {
            if (! isset($offered[$scope])) {
                throw new ServiceAccountDenied("Unbekannter Scope «{$scope}».");
            }
            $abilities = array_key_exists($scope, $explicit)
                ? array_map('strval', (array) $explicit[$scope])
                : array_values(array_filter(array_keys(Abilities::all()), fn (string $a): bool => Abilities::scopeFor($a) === $scope));
            if ($abilities === [] || ! Gate::forUser($actor)->any($abilities)) {
                throw new ServiceAccountDenied("Scope «{$scope}» geht über die eigenen Rechte hinaus.");
            }
        }
    }

    /**
     * @param  callable(): void  $rules
     * @param  array<mixed>|null  $details
     */
    private function guard(Authenticatable $actor, ?ServiceAccount $account, ?ServiceAccountToken $token, string $action, callable $rules, ?array $details = null): void
    {
        try {
            $rules();
        } catch (ServiceAccountDenied $e) {
            $this->log($actor, $account, $token, $action, ['reason' => $e->getMessage()] + ($details ?? []), 'denied');

            throw $e;
        }
        $this->log($actor, $account, $token, $action, $details);
    }

    /**
     * Fehler der Einstellungen `legacy_scopes`, `stored_aliases` und `models` (#301); leer, wenn alles stimmt. Der Core prüft sie beim
     * Start der Anwendung und in `assertServiceAccountsConform()`, nicht erst beim Speichern.
     *
     * @param  bool  $strict  auch Ziele melden, die das Modul nicht anbietet: Sie wirken nicht, sind aber meist ein Tippfehler
     * @return list<string>
     */
    public static function configurationProblems(bool $strict = true): array
    {
        $problems = [];
        foreach ([self::accountModel(...), self::tokenModel(...), self::auditModel(...), self::legacy(...)] as $check) {
            try {
                $check();
            } catch (LogicException $e) {
                $problems[] = $e->getMessage();
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        $offered = self::scopes();
        foreach ($strict ? (array) config('eduksx.service_accounts.legacy_scopes', []) : [] as $old => $new) {
            foreach (array_map(strval(...), (array) $new) as $scope) {
                if (! isset($offered[$scope]) && ! array_key_exists($scope, self::legacy())) {
                    $problems[] = "eduksx.service_accounts.legacy_scopes: «{$old}» verweist auf den unbekannten Scope «{$scope}».";
                }
            }
        }
        foreach (array_keys((array) config('eduksx.service_accounts.stored_aliases', [])) as $scope) {
            if (! $strict && ! isset($offered[(string) $scope])) {
                continue;
            }
            if (! isset($offered[(string) $scope])) {
                $problems[] = "eduksx.service_accounts.stored_aliases: «{$scope}» ist kein angebotener Scope.";

                continue;
            }
            try {
                self::stored([(string) $scope]);
            } catch (LogicException $e) {
                $problems[] = $e->getMessage();
            }
        }

        return $problems;
    }

    /**
     * Kein Start mit Aliasen, die mehr Rechte gäben als vergeben (#301).
     *
     * @internal
     */
    public static function assertConfigured(): void
    {
        $problems = self::configurationProblems(false);
        if ($problems !== []) {
            throw new LogicException(implode(' ', $problems));
        }
    }

    /** @param  array<mixed>|null  $details */
    private function log(?Authenticatable $actor, ?ServiceAccount $account, ?ServiceAccountToken $token, string $action, ?array $details, string $result = 'ok'): void
    {
        self::auditModel()::query()->create([
            'service_account_id' => $account?->id,
            'token_id' => $token?->id,
            'actor_id' => $actor !== null ? (string) $actor->getAuthIdentifier() : null,
            'actor_label' => $actor === null ? 'Token' : null,
            'action' => $action,
            'details' => $details,
            'result' => $result,
        ] + ServiceAccessLog::organization($account?->organization_id));
    }
}
