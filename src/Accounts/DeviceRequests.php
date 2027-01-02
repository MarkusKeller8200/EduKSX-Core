<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use stdClass;

/**
 * Anfragen am Gerät einer lernenden Person, die eine Lehrperson mit der Kennzahl vom Bildschirm bestätigt (KONZEPT-ANMELDUNG §3e PL9):
 * gemeinsamer Bau für {@see StudentPasskeys} und {@see StudentPasswords}. Einlösen lässt sich eine Anfrage nur in der Sitzung, in der sie
 * entstand; die Antwort am Gerät ist immer dieselbe, ob es das Konto gibt oder nicht. Wer bestätigen darf, prüft die aufrufende Klasse.
 *
 * @internal
 */
final class DeviceRequests
{
    public const MINUTES = 15;

    /** Falsche Kennzahlen, bis die offenen Anfragen des Kontos verfallen. */
    private const ATTEMPTS = 3;

    /** Offene Anfragen je Konto: Eine fremde Anfrage verdrängt die eigene nicht gleich. */
    private const OPEN = 10;

    private const PER_HOUR = 30;

    private const PER_HOUR_AND_ADDRESS = 8;   // kleiner als OPEN: Eine fremde Adresse allein verdrängt nichts

    /**
     * @param  string  $session  Schlüssel in der Sitzung
     * @param  string  $purpose  Vorsatz für Bremse und Prüfwert der Kennzahl
     * @param  string  $refused  Aktion im Sicherheitsprotokoll, wenn die Grenze je Konto erreicht ist
     */
    public function __construct(private readonly string $table, private readonly string $session, private readonly string $purpose, private readonly string $refused) {}

    /**
     * Kennzahl zeigen; eine Anfrage entsteht nur mit Konto.
     *
     * @param  PasskeyAccount|null  $account  null, wenn es kein passendes gibt
     * @param  array<string, string>  $extra  weitere Spalten der Anfrage
     */
    public function present(Request $request, ?PasskeyAccount $account, array $extra = []): string
    {
        $number = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = Str::random(64);
        $until = CarbonImmutable::now()->addMinutes(self::MINUTES);
        $id = $account !== null && $this->belowLimit($account, $request->ip()) ? $this->open($account, $extra, $number, $token, $until) : null;
        $request->session()->put($this->session, ['id' => $id, 'token' => $token, 'number' => $number, 'until' => $until->getTimestamp()]);

        return $number;
    }

    /**
     * Fällt eine Anfrage vorher weg (verdrängt, drei falsche Kennzahlen), bleibt sie bis zum Ablauf «waiting»: Sonst verriete die
     * Antwort, dass es das Konto gibt.
     *
     * @return array{status: 'waiting'|'confirmed'|'expired', number: string}|null null = keine Anfrage
     */
    public function status(Request $request): ?array
    {
        $held = $this->held($request);
        if ($held === null) {
            return null;
        }
        $status = 'waiting';
        if ($held['until'] <= now()->getTimestamp()) {
            $status = 'expired';
        } elseif ($held['id'] !== null) {
            $row = $this->own($held);
            $status = $row !== null && $row->confirmed_at !== null ? 'confirmed' : 'waiting';
        }

        return ['status' => $status, 'number' => $held['number']];
    }

    /** Bestätigte Anfrage dieser Sitzung einlösen, genau einmal. */
    public function redeem(Request $request): ?stdClass
    {
        $held = $this->held($request);
        $row = $held === null ? null : DB::transaction(function () use ($held): ?stdClass {
            $row = $this->own($held, lock: true);
            if ($row === null || $row->confirmed_at === null) {
                return null;
            }
            DB::table($this->table)->whereRaw('lower(account_id) = ?', [strtolower((string) $row->account_id)])->delete();   // auch eine Freigabe an einem anderen Gerät

            return $row;
        });
        $request->session()->forget($this->session);

        return $row;
    }

    /** @return list<stdClass> offene Anfragen einer Organisation, je Konto die neuste */
    public function waiting(?string $organizationId): array
    {
        $rows = DB::table($this->table)->when($organizationId === null, fn (Builder $q) => $q->whereNull('organization_id'), fn (Builder $q) => $q->where('organization_id', $organizationId))
            ->whereNull('confirmed_at')->where('expires_at', '>', now())->orderByDesc('created_at')->get();

        return array_values($rows->unique('account_id')->all());
    }

    /**
     * Anfrage mit dieser Kennzahl bestätigen, in einer Transaktion des Aufrufers; die übrigen des Kontos fallen weg. Ohne Treffer zählt
     * der Versuch gegen alle offenen Anfragen des Kontos.
     */
    public function confirm(string $accountId, string $number): ?stdClass
    {
        $open = DB::table($this->table)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->whereNull('confirmed_at')->where('expires_at', '>', now())->lockForUpdate()->get();
        $ids = $open->pluck('id')->all();
        $row = $open->first(fn (stdClass $row): bool => hash_equals((string) $row->number_hash, $this->numberHash((string) $row->id, trim($number))));
        if (! $row instanceof stdClass) {
            DB::table($this->table)->whereIn('id', $ids)->increment('attempts');
            DB::table($this->table)->whereIn('id', $ids)->where('attempts', '>=', self::ATTEMPTS)->delete();

            return null;
        }
        DB::table($this->table)->where('id', $row->id)->update(['confirmed_at' => now()]);
        DB::table($this->table)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->where('id', '<>', $row->id)->delete();   // auch schon bestätigte an einem verlassenen Gerät

        return $row;
    }

    public function prune(): void
    {
        DB::table($this->table)->where('expires_at', '<=', now())->delete();
    }

    /** @param  array<string, string>  $extra */
    private function open(PasskeyAccount $account, array $extra, string $number, #[\SensitiveParameter] string $token, CarbonImmutable $until): string
    {
        return DB::transaction(function () use ($account, $extra, $number, $token, $until): string {
            $rows = DB::table($this->table)->whereRaw('lower(account_id) = ?', [strtolower($account->id)]);
            $keep = (clone $rows)->where('expires_at', '>', now())->orderByDesc('created_at')->orderByDesc('id')->limit(self::OPEN - 1)->pluck('id')->all();
            $rows->whereNotIn('id', $keep)->delete();
            $id = (string) Str::uuid7();
            DB::table($this->table)->insert([...$extra, 'id' => $id, 'organization_id' => $account->organizationId, 'account_id' => $account->id, 'number_hash' => $this->numberHash($id, $number),
                'token_hash' => hash('sha256', $token), 'attempts' => 0, 'expires_at' => $until, 'created_at' => now()]);

            return $id;
        });
    }

    /**
     * Je Konto und je Konto und Adresse: Jemand von ausserhalb kann das Zurücksetzen in der Schule nicht verbrauchen. Ist die Grenze erreicht,
     * steht das einmal je Stunde im Sicherheitsprotokoll; die Antwort bleibt gleich.
     */
    private function belowLimit(PasskeyAccount $account, ?string $address): bool
    {
        $id = strtolower($account->id);
        $all = "{$this->purpose}:".PseudonymousKey::of($this->purpose, $id);
        $here = "{$this->purpose}-ip:".PseudonymousKey::of($this->purpose, $id.'|'.$address);
        if (! RateLimiter::tooManyAttempts($all, self::PER_HOUR) && ! RateLimiter::tooManyAttempts($here, self::PER_HOUR_AND_ADDRESS)) {
            RateLimiter::hit($all, 3600);
            RateLimiter::hit($here, 3600);

            return true;
        }
        if (RateLimiter::hit($all.':noted', 3600) === 1) {
            PasskeyRequirement::log($this->refused, null, $account->id, $account->organizationId, ['cause' => 'limit'], 'denied');
        }

        return false;
    }

    /** Die Kennzahl ist kurz: ohne den Schlüssel der Anwendung liesse sie sich aus dem Hash erraten. */
    private function numberHash(string $id, string $number): string
    {
        return hash('sha256', PseudonymousKey::of($this->purpose.'-number', $id.'|'.$number));
    }

    /** @return array{id: string|null, token: string, number: string, until: int}|null */
    private function held(Request $request): ?array
    {
        $held = $request->hasSession() ? $request->session()->get($this->session) : null;

        return is_array($held) && is_string($held['token'] ?? null) && is_string($held['number'] ?? null)
            ? ['id' => is_string($held['id'] ?? null) ? $held['id'] : null, 'token' => $held['token'], 'number' => $held['number'], 'until' => (int) ($held['until'] ?? 0)] : null;
    }

    /** @param  array{id: string|null, token: string, number: string, until: int}  $held */
    private function own(array $held, bool $lock = false): ?stdClass
    {
        $row = $held['id'] === null ? null : DB::table($this->table)->where('id', $held['id'])->where('token_hash', hash('sha256', $held['token']))->where('expires_at', '>', now())
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();

        return $row instanceof stdClass ? $row : null;
    }
}
