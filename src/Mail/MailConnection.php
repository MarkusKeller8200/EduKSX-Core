<?php

namespace EduKSX\Core\Mail;

use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Verbindung für den E-Mail-Versand (#85, #88): SMTP-Server, Microsoft 365 (Graph) oder Google Workspace (Gmail-API).
 *
 * Zugangsdaten stehen nur verschlüsselt (APP_KEY) in `credentials` und werden nie ausgegeben: `toPublicArray()` nennt
 * nur, welche gesetzt sind. Jede Änderung steht in der Historie (Zugangsdaten und Personendaten nur als «changed»).
 *
 * @property string $id
 * @property string $name
 * @property string $provider
 * @property bool $is_default
 * @property bool $is_active
 * @property string|null $host
 * @property int|null $port
 * @property string|null $encryption
 * @property string|null $username
 * @property string|null $tenant_id
 * @property string|null $client_id
 * @property array<string, string>|null $credentials
 * @property string $from_address
 * @property string|null $from_name
 * @property string|null $reply_to
 * @property string|null $signature
 * @property string $signature_format
 * @property Carbon|null $verified_at
 * @property Carbon $created_at
 * @property string|null $created_by_id
 * @property Carbon $updated_at
 * @property string|null $updated_by_id
 * @property int $lock_version
 *
 * @api
 */
final class MailConnection extends Model
{
    use HasUuids, OptimisticLocking;

    /** Felder mit Zugangsdaten je Anbieter (in `credentials`). */
    public const SECRETS = [
        'smtp' => ['password'],
        'microsoft' => ['client_secret'],
        'google' => ['private_key'],
        'log' => [],
    ];

    protected $guarded = ['id', 'lock_version', 'created_at', 'updated_at', 'created_by_id', 'updated_by_id', 'verified_at'];

    protected $hidden = ['credentials'];

    protected $attributes = ['is_default' => false, 'is_active' => true, 'signature_format' => 'text', 'lock_version' => 0];

    public function getTable(): string
    {
        return (string) config('eduksx.mail.table', 'mail_connections');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'port' => 'integer',
            'credentials' => 'encrypted:array',
            'verified_at' => 'datetime',
            'lock_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        self::creating(function (MailConnection $c): void {
            $c->created_by_id ??= DataChanges::actor()->id;
            $c->updated_by_id ??= $c->created_by_id;
        });
        self::updating(function (MailConnection $c): void {
            $c->updated_by_id = DataChanges::actor()->id;
        });
        // Historie (A7) wie RecordsDataChanges; Zugangsdaten und Personendaten nur als «changed» (DataClasses)
        self::created(fn (MailConnection $c) => DataChanges::record($c, 'created'));
        self::updated(fn (MailConnection $c) => DataChanges::record($c, 'updated'));
        self::deleted(fn (MailConnection $c) => DataChanges::record($c, 'deleted'));
    }

    /** Name des Mailers in `mail.mailers`, z. B. für Mail::mailer(). */
    public function mailer(): string
    {
        return MailConnections::MAILER_PREFIX.$this->id;
    }

    /** Gespeichertes Geheimnis (entschlüsselt) oder ''. */
    public function secret(string $key): string
    {
        return (string) ($this->credentials[$key] ?? '');
    }

    /** @return list<string> gesetzte Zugangsdaten (nur die Namen) */
    public function secretsSet(): array
    {
        return array_keys(array_filter($this->credentials ?? [], fn (string $v): bool => $v !== ''));
    }

    /** Geprüft = erfolgreiche Testmail seit der letzten Änderung. */
    public function verified(): bool
    {
        return $this->verified_at !== null;
    }

    /**
     * Für Formular und API, ohne Zugangsdaten.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'provider' => $this->provider,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'host' => $this->host,
            'port' => $this->port,
            'encryption' => $this->encryption,
            'username' => $this->username,
            'tenant_id' => $this->tenant_id,
            'client_id' => $this->client_id,
            'secrets_set' => $this->secretsSet(),
            'from_address' => $this->from_address,
            'from_name' => $this->from_name,
            'reply_to' => $this->reply_to,
            'signature' => $this->signature,
            'signature_format' => $this->signature_format,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'lock_version' => $this->lock_version,
        ];
    }
}
