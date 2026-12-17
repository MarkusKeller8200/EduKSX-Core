<?php

namespace EduKSX\Core\Service;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * Protokoll der Servicekonten (#51, Quelle Glossary #47): Anlage, Token, Widerruf, Sperre und abgewiesene Zugriffe mit
 * Ergebnis. Nur anfügen; `event_id` (UUID v7) zum Zusammenführen über Module.
 *
 * @property int $id
 * @property string $event_id
 * @property string|null $service_account_id
 * @property string|null $token_id
 * @property string|null $actor_id
 * @property string|null $actor_label
 * @property string $action
 * @property array<mixed>|null $details
 * @property string $result ok | denied
 * @property CarbonImmutable $created_at
 *
 * @experimental
 */
class ServiceAccountAudit extends Model
{
    public const UPDATED_AT = null;

    public const RESULTS = ['ok', 'denied'];

    /** @var list<string> */
    protected $fillable = ['service_account_id', 'token_id', 'actor_id', 'actor_label', 'action', 'details', 'result'];

    public function getTable(): string
    {
        return (string) config('eduksx.service_accounts.tables.audit', 'service_account_audit');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $audit): void {
            $audit->event_id ??= (string) Str::uuid7();
        });
        static::updating(fn (): never => throw new LogicException('Protokolleinträge sind unveränderlich.'));
    }
}
