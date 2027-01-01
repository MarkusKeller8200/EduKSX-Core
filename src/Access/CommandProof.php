<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\EmergencyAccess as FederationEmergencyAccess;
use EduKSX\Core\Mail\MailDelivery;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Nachweis eines heiklen Befehls auf dem Server (Architektur KONZEPT-ROLLEN §8o SB2–SB5; #555): Auftragsreferenz, Kürzel der
 * ausführenden Person und, wo es zwei Personen braucht, Antrag und Bestätigung in zwei Aufrufen.
 *
 * - Der Antrag gilt 7 Tage und genau für die Angaben, mit denen er gestellt ist; die zweite Person gibt sie selbst nochmals ein.
 * - Die Bestätigung steht mit beiden Kürzeln im Protokoll, bevor der Schritt läuft.
 * - Ein Antrag gilt für eine Ausführung. Weist der Befehl den Schritt danach ab, bleibt der Antrag bis zum Verfall offen.
 * - Jeder Lauf, auch der abgewiesene, steht im Sicherheitsprotokoll und geht als Meldung ohne Konto und Kürzel an die Funktionsadresse.
 * - Das Kürzel ist eine Angabe, kein Beweis (SB4): Der Betrieb gleicht die Einträge monatlich mit dem Anmeldeprotokoll des Servers ab.
 *
 * @internal
 */
final class CommandProof
{
    public const TABLE = 'command_requests';

    public const VALID_DAYS = 7;

    /** Persönliches Kürzel: kein Name, keine Adresse. */
    public const MARK_PATTERN = '/^[A-Za-z][A-Za-z0-9]{1,7}$/';

    public const OPTIONS = ' {--auftrag= : Geschäfts- oder Beschlussnummer des schriftlichen Auftrags, ohne Namen} {--kuerzel= : persönliches Kürzel der ausführenden Person, 2 bis 8 Zeichen}';

    public const OPTIONS_TWO = self::OPTIONS.' {--bestaetigen : Antrag einer anderen Person mit denselben Angaben bestätigen und ausführen}';

    /** Ergebnis eines Laufs → Ergebnis im Sicherheitsprotokoll. */
    public const OUTCOMES = ['requested' => 'ok', 'confirmed' => 'ok', 'executed' => 'ok', 'denied' => 'denied', 'failed' => 'failed'];

    /** Bereich des Eintrags; davon hängt die Frist ab (SB5). */
    public const AREAS = ['access', 'accounts', 'breakglass'];

    private ?string $requestedBy = null;

    /** @var array<string, mixed>|null der eingelöste Antrag */
    private ?array $claimed = null;

    /**
     * @param  'access'|'accounts'|'breakglass'  $area
     * @param  string  $command  Name des Befehls
     * @param  string  $step  Schritt, Kleinbuchstaben und «_»
     * @param  list<string>  $scope  weitere Angaben, die beim Bestätigen gleich sein müssen
     */
    public function __construct(
        public readonly string $area,
        private readonly string $command,
        private readonly string $step,
        private readonly string $reference,
        private readonly string $mark,
        private readonly ?string $organizationId = null,
        private readonly ?string $account = null,
        private readonly array $scope = [],
    ) {}

    /** Tabelle der Anträge angelegt (Migration 2026_12_30_000200)? */
    public static function installed(): bool
    {
        return KnownTables::has(self::TABLE);
    }

    /** Erste Einrichtung in Entwicklung und Test: dort genügt eine Person (SB3). */
    public static function setupAlone(): bool
    {
        return ! Module::isProduction() && app()->environment(AccessState::BESIDE_ENVIRONMENTS);
    }

    /** @return list<string> Was am Nachweis fehlt */
    public function problems(bool $twoPeople): array
    {
        $problems = [];
        if (! $this->validReference()) {
            $problems[] = '--auftrag: '.PlatformAssignments::REFERENCE_HINT;
        }
        if (! $this->validMark()) {
            $problems[] = '--kuerzel: Bitte das persönliche Kürzel der ausführenden Person angeben (2 bis 8 Buchstaben und Ziffern, beginnt mit einem Buchstaben; kein Name).';
        }
        if (! $twoPeople) {
            return $problems;
        }
        if (! self::installed()) {
            $problems[] = 'Die Tabelle der Anträge fehlt (php artisan vendor:publish --tag=eduksx-security-migrations, dann migrate).';
        }
        $missing = self::setupAlone() ? null : self::undelivered($this->area);
        if ($missing !== null) {
            $problems[] = $missing;
        }

        return $problems;
    }

    /**
     * Antrag stellen; ein eigener offener Antrag mit denselben Angaben beginnt neu.
     *
     * @param  bool  $always  Notausgang: geht auch, wenn sich der Eintrag im Sicherheitsprotokoll nicht schreiben lässt
     * @return CarbonImmutable gültig bis
     *
     * @throws AssignmentRefused
     */
    public function request(bool $always = false): CarbonImmutable
    {
        self::prune();
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $until = $now->addDays(self::VALID_DAYS);
        DB::transaction(function () use ($now, $until, $always): void {
            $open = DB::table(self::TABLE)->where('request_key', $this->key())->lockForUpdate()->first();
            if ($open !== null && ! $this->isMark((string) $open->requested_by)) {
                throw new AssignmentRefused(['Dieser Schritt ist schon von einer anderen Person beantragt. Mit --bestaetigen bestätigen.']);
            }
            DB::table(self::TABLE)->where('request_key', $this->key())->delete();
            $created = DB::table(self::TABLE)->insertOrIgnore(['id' => (string) Str::uuid7(), 'command' => $this->command, 'step' => $this->step, 'organization_id' => $this->organizationId, 'account' => $this->account,
                'reference' => $this->reference, 'requested_by' => $this->mark, 'request_key' => $this->key(), 'created_at' => $now->format('Y-m-d H:i:s'), 'expires_at' => $until->format('Y-m-d H:i:s')]);
            if ($created !== 1) {
                throw new AssignmentRefused(['Derselbe Schritt ist soeben beantragt worden. Bitte den Stand klären und nochmals versuchen.']);
            }
            $this->evidence('requested', $always);   // ohne Eintrag kein Antrag
        });

        return $until;
    }

    /**
     * Antrag einer anderen Person einlösen. Zwei gleichzeitige Bestätigungen führen nie zweimal aus.
     *
     * @param  bool  $always  wie bei {@see request()}
     *
     * @throws AssignmentRefused
     */
    public function claim(bool $always = false): void
    {
        self::prune();
        DB::transaction(function () use ($always): void {
            $open = DB::table(self::TABLE)->where('request_key', $this->key())->lockForUpdate()->first();
            if ($open === null) {
                throw new AssignmentRefused(['Es gibt keinen offenen Antrag mit genau diesen Angaben. Auftrag und alle Angaben müssen gleich sein; ein Antrag verfällt nach '.self::VALID_DAYS.' Tagen.']);
            }
            $this->requestedBy = (string) $open->requested_by;
            if ($this->isMark($this->requestedBy)) {
                throw new AssignmentRefused(['Bestätigen muss eine andere Person als die, die beantragt hat.']);
            }
            if (DB::table(self::TABLE)->where('id', $open->id)->delete() !== 1) {
                throw new AssignmentRefused(['Der Antrag ist soeben bestätigt worden.']);
            }
            $this->claimed = (array) $open;
            $this->evidence('confirmed', $always);   // vor der Ausführung: Beide Kürzel stehen fest, auch wenn der letzte Eintrag scheitert
        });
    }

    /** @param  'requested'|'confirmed'  $outcome */
    private function evidence(string $outcome, bool $always): void
    {
        try {
            DB::transaction(fn () => $this->log($outcome));   // eigener Sicherungspunkt: PostgreSQL bricht sonst den ganzen Antrag ab
        } catch (Throwable $e) {
            if (! $always) {
                throw $e;
            }
            self::failed($e);
        }
    }

    /** Nicht ausgeführt: Der Antrag bleibt bis zu seinem Verfall offen. */
    public function giveBack(): void
    {
        if ($this->claimed === null) {
            return;
        }
        DB::table(self::TABLE)->insertOrIgnore($this->claimed);
        $this->claimed = null;
    }

    /**
     * Lauf im Sicherheitsprotokoll festhalten (SB5). Unzulässige Angaben stehen nie darin: Sie könnten einen Namen nennen.
     *
     * @param  key-of<self::OUTCOMES>  $outcome
     */
    public function log(string $outcome): void
    {
        SecurityLog::step($this->area.'.command.'.$outcome, $this->account !== null && $this->account !== '' ? ['type' => 'account', 'id' => $this->account] : null, self::OUTCOMES[$outcome], $this->organizationId,
            array_filter(['command' => $this->command, 'step' => $this->step, 'mark' => $this->validMark() ? $this->mark : null, 'requested_by_mark' => $this->requestedBy], fn (?string $value): bool => $value !== null),
            $this->validReference() ? $this->reference : null, new Actor('console'));
    }

    /**
     * Meldung an die Funktionsadresse und Ereignis fürs Modul. Ein Fehler hält nichts auf.
     *
     * @param  key-of<self::OUTCOMES>  $outcome
     * @param  bool  $mail  false: Der Schritt hat seine eigene Meldung ausgelöst
     * @return bool Meldung eingereiht und der Versandweg gibt sie hinaus (#667)
     */
    public function notify(string $outcome, bool $mail = true): bool
    {
        $sent = ! $mail && MailDelivery::sends();   // die eigene Meldung des Schritts nimmt denselben Versandweg
        foreach ($mail ? self::contacts($this->area) : [] as $address) {
            try {
                Mail::to($address)->queue(new CommandNoticeMail($this->command, $this->step, $outcome, CarbonImmutable::now('UTC')->toIso8601String()));
                $sent = $sent || MailDelivery::reaches($address);
            } catch (Throwable $e) {
                rescue(fn () => Log::warning('eduksx.command.notice_failed', ['exception' => $e::class]), report: false);   // nie der Text: er kann die Adresse nennen
            }
        }
        try {
            CommandRun::dispatch($this->command, $this->step, $outcome, $this->organizationId, $this->validReference() ? $this->reference : null);
        } catch (Throwable $e) {
            self::failed($e);
        }

        return $sent;
    }

    /**
     * Fehler beim Festhalten eines Befehls melden: nie den Text, er kann die Werte der Abfrage nennen (Kürzel, Geschäftsnummer).
     *
     * @internal
     */
    public static function failed(Throwable $e): void
    {
        rescue(fn () => Log::error('eduksx.command.evidence_failed', ['exception' => $e::class, 'code' => (string) $e->getCode()]), report: false);
    }

    /**
     * Funktionsadressen der Meldung: die eigene, sonst jene der Benutzerverwaltung, sonst jene der Notfallkonten.
     *
     * Schritte an Notfallkonten gehen an deren Adressen (NK5).
     *
     * @return list<string>
     */
    public static function contacts(string $area = 'access'): array
    {
        foreach ($area === 'breakglass' && FederationEmergencyAccess::contacts() !== [] ? [] : ['eduksx.commands.contact', 'eduksx.account_management.contact'] as $key) {
            $address = config($key);
            if (is_string($address) && filter_var(trim($address), FILTER_VALIDATE_EMAIL) !== false) {
                return [Str::lower(trim($address))];
            }
        }

        return FederationEmergencyAccess::contacts();
    }

    /** Warum eine Meldung niemanden erreicht; null, wenn sie mindestens eine Adresse erreicht (#667). */
    public static function undelivered(string $area = 'access'): ?string
    {
        $contacts = self::contacts($area);

        return match (true) {
            $contacts === [] => 'Für die Meldung fehlt eine Funktionsadresse (EDUKSX_COMMAND_CONTACT).',
            ! MailDelivery::sends() => 'Der Mailversand ist nicht eingerichtet (MAIL_MAILER gibt nichts hinaus): Meldungen zu heiklen Befehlen erreichen niemanden.',
            array_filter($contacts, MailDelivery::reaches(...)) === [] => 'Die Umleitung auf dev und test hält die Meldung auf: EDUKSX_MAIL_REDIRECT_TO oder EDUKSX_MAIL_ALLOWED_DOMAINS setzen.',
            default => null,
        };
    }

    /** @return int gelöschte, verfallene Anträge */
    public static function prune(): int
    {
        return self::installed() ? DB::table(self::TABLE)->where('expires_at', '<=', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'))->delete() : 0;
    }

    private function isMark(string $mark): bool
    {
        return strtolower($mark) === strtolower($this->mark);
    }

    private function validReference(): bool
    {
        return preg_match(PlatformAssignments::REFERENCE_PATTERN, $this->reference) === 1;
    }

    private function validMark(): bool
    {
        return preg_match(self::MARK_PATTERN, $this->mark) === 1;
    }

    private function key(): string
    {
        return hash('sha256', (string) json_encode([$this->command, $this->step, $this->reference, $this->organizationId, $this->account, $this->scope]));
    }
}
