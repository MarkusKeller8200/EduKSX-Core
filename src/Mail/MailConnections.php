<?php

namespace EduKSX\Core\Mail;

use EduKSX\Core\Mail\Transport\OAuthTransport;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidatorInstance;
use Throwable;

/**
 * E-Mail-Versand als gemeinsamer Baustein (#85), herausgelöst aus dem Glossary (`App\Support\MailSettings`,
 * `MailSetup`, #219, #40) und erweitert: mehrere Verbindungen, genau eine Standard-Verbindung, weitere aktiv oder
 * inaktiv (#88); SMTP und Testmail je Verbindung (#89); Signatur und Antwortadresse (#90); Microsoft 365 über Graph
 * (#91), auch mit angemeldetem Versandkonto ({@see MicrosoftSignIn}, #695), und Google Workspace über die Gmail-API (#92), beide nur mit OAuth.
 *
 * - Jede aktive Verbindung ist ein Mailer `eduksx-<id>`; die Standard-Verbindung wird `mail.default` mit ihrem
 *   Absender. Übernommen wird erst, wenn Mail gebraucht wird (nicht beim Start: sonst landeten Werte mit
 *   `config:cache` in der Datei); Zugangsdaten gelangen nie in die Konfiguration, die Transportschicht liest sie selbst.
 * - Umgebung hat Vorrang: `eduksx.mail.environment` = true (z. B. MAIL_MAILER auf dem Server) sperrt die Administration.
 * - Jede Änderung setzt «geprüft» zurück; erst nach einer erfolgreichen Testmail gilt der Versand als eingerichtet und
 *   wird die Standard-Verbindung `mail.default` (#117; abschaltbar mit `eduksx.mail.default_requires_test` = false).
 *   Bis dahin gilt der Mailer aus der Umgebung.
 * - Änderungen und Testmails stehen im Sicherheitsprotokoll (`mail.connection_*`), nur mit ID, Anbieter und Namen der
 *   geänderten Felder, nie mit Adressen oder Zugangsdaten (#117).
 *
 * Rechte, Routen und Seite legt das Modul fest (Controller `Http\Controllers\MailConnectionController`).
 *
 * @api
 */
final class MailConnections
{
    public const MAILER_PREFIX = 'eduksx-';

    public const PROVIDERS = ['smtp', 'microsoft', 'google', 'log'];

    public const ENCRYPTIONS = ['none', 'starttls', 'tls'];

    /** Microsoft 365: App-Registrierung mit eigenem Zugriff oder angemeldetes Versandkonto (#695). */
    public const AUTH_METHODS = ['app', 'account'];

    /** Mailer, die nichts versenden. */
    private const NOT_SENDING = ['log', 'array', 'null'];

    /**
     * Vorlagen der gängigen Anbieter (im Glossary «Vorlage»). Microsoft 365 und Google Workspace nur über OAuth
     * (Entscheid 07.12.2026); weitere Versanddienste erst nach Prüfung des Datenschutzes.
     *
     * @return array<string, array{provider: string, host?: string, port?: int, encryption?: string, hint: string}>
     */
    public static function presets(): array
    {
        return [
            'Microsoft 365' => ['provider' => 'microsoft', 'hint' => 'App-Registrierung mit der Anwendungsberechtigung Mail.Send, beschränkt auf das Absenderpostfach.'],
            'Google Workspace' => ['provider' => 'google', 'hint' => 'Dienstkonto mit domänenweiter Delegation, nur Bereich gmail.send.'],
            'Infomaniak' => ['provider' => 'smtp', 'host' => 'mail.infomaniak.com', 'port' => 465, 'encryption' => 'tls', 'hint' => 'Adresse und Passwort des Postfachs.'],
            'Hostinger' => ['provider' => 'smtp', 'host' => 'smtp.hostinger.com', 'port' => 465, 'encryption' => 'tls', 'hint' => 'Adresse und Passwort des Postfachs.'],
            'Eigener SMTP-Server' => ['provider' => 'smtp', 'port' => 587, 'encryption' => 'starttls', 'hint' => 'Angaben des eigenen Servers.'],
        ];
    }

    /** Anbieter «log» schreibt ganze Mails ins Log: nur in Entwicklung und Test (#117). */
    public static function logProviderAllowed(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    /** Der Versand ist über die Umgebung eingestellt; die Administration ist gesperrt. */
    public static function locked(): bool
    {
        return (bool) config('eduksx.mail.environment', false);
    }

    /** @return list<MailConnection> Standard zuerst, dann nach Name */
    public static function all(): array
    {
        return array_values(MailConnection::query()->orderByDesc('is_default')->orderBy('name')->get()->all());
    }

    public static function find(string $id): MailConnection
    {
        $connection = MailConnection::query()->find($id);
        if (! $connection instanceof MailConnection) {
            throw ProblemException::common(404, 'not_found', 'Verbindung nicht gefunden.');
        }

        return $connection;
    }

    public static function default(): ?MailConnection
    {
        try {
            $connection = MailConnection::query()->where('is_default', true)->first();
        } catch (Throwable) {
            return null;   // vor der Migration
        }

        return $connection instanceof MailConnection ? $connection : null;
    }

    /**
     * Verbindung anlegen. Die erste wird Standard.
     *
     * @param  array<string, mixed>  $input
     */
    public static function create(array $input): MailConnection
    {
        self::assertUnlocked();
        $data = self::validate($input, null);

        $connection = DB::transaction(function () use ($data): MailConnection {
            $connection = new MailConnection;
            self::fill($connection, $data);
            if (! MailConnection::query()->where('is_default', true)->exists()) {
                $connection->is_default = true;
                $connection->is_active = true;
            }
            $connection->save();

            return $connection;
        });
        self::protocol('created', $connection);
        self::apply(force: true);

        return $connection;
    }

    /**
     * Verbindung ändern; leere Zugangsdaten = bisherige behalten, ausser `remove_secrets` nennt sie. Setzt «geprüft»
     * zurück. `lock_version` (falls angegeben) schützt vor dem Überschreiben fremder Änderungen (409).
     *
     * @param  array<string, mixed>  $input
     */
    public static function update(string $id, array $input): MailConnection
    {
        self::assertUnlocked();
        $connection = self::find($id);
        $connection->assertLockVersion($input['lock_version'] ?? null);
        $data = self::validate($input, $connection);
        $before = clone $connection;
        self::fill($connection, $data);
        if ($connection->isDirty()) {
            $fields = array_keys($connection->getDirty());
            $connection->verified_at = null;
            $connection->save();
            OAuthTransport::forget($connection->id);
            self::protocol('updated', $connection, ['fields' => $fields, 'provider_before' => $before->provider]);
        }
        self::apply(force: true);

        return $connection;
    }

    /** Verbindung zur Standard-Verbindung machen (wird dabei aktiv). */
    public static function makeDefault(string $id): MailConnection
    {
        self::assertUnlocked();
        $connection = self::find($id);
        DB::transaction(function () use ($connection): void {
            foreach (MailConnection::query()->where('is_default', true)->whereKeyNot($connection->id)->get() as $old) {
                $old->is_default = false;
                $old->save();
            }
            $connection->is_default = true;
            $connection->is_active = true;
            $connection->save();
        });
        self::protocol('default_set', $connection);
        self::apply(force: true);

        return $connection;
    }

    /** Aktiv oder inaktiv setzen; die Standard-Verbindung bleibt immer aktiv. */
    public static function setActive(string $id, bool $active): MailConnection
    {
        self::assertUnlocked();
        $connection = self::find($id);
        if (! $active && $connection->is_default) {
            throw ProblemException::common(409, 'conflict', 'Die Standard-Verbindung kann nicht ausgeschaltet werden. Zuerst eine andere zum Standard machen.');
        }
        $connection->is_active = $active;
        $connection->save();
        self::protocol($active ? 'activated' : 'deactivated', $connection);
        self::apply(force: true);

        return $connection;
    }

    /** Verbindung löschen; die Standard-Verbindung nur, wenn sie die letzte ist. */
    public static function delete(string $id): void
    {
        self::assertUnlocked();
        $connection = self::find($id);
        if ($connection->is_default && MailConnection::query()->count() > 1) {
            throw ProblemException::common(409, 'conflict', 'Die Standard-Verbindung kann nicht gelöscht werden. Zuerst eine andere zum Standard machen.');
        }
        $connection->delete();
        OAuthTransport::forget($connection->id);
        self::protocol('deleted', $connection);
        self::apply(force: true);
    }

    /**
     * Testmail über eine Verbindung senden (sofort, nicht über die Warteschlange), auch über eine inaktive (#109).
     * Nicht bei gesperrter Administration (#117, 409).
     * Erfolg: «geprüft am» setzen.
     * Fehler: fester Text je Grund ({@see TestMailFailure}, #598); nie die Rohmeldung des Servers, auch nicht im Server-Log (#117).
     */
    public static function test(string $id, string $to): MailConnection
    {
        self::assertUnlocked();
        $connection = self::find($id);
        Validator::make(['to' => $to], ['to' => ['required', 'email', 'max:190']])->validate();
        if (MailRedirect::drops($to)) {
            throw ProblemException::common(422, 'mail_test_failed', 'Die Testmail ging nicht hinaus. Ausserhalb der Produktion gehen Mails nur an erlaubte Domains.',
                errors: ['to' => ['Diese Adresse ist hier nicht erlaubt. Der Betrieb kann EDUKSX_MAIL_REDIRECT_TO oder EDUKSX_MAIL_ALLOWED_DOMAINS setzen.']]);
        }
        self::apply(force: true);
        // Inaktive Verbindungen sind kein Mailer; für die Testmail kurz anlegen, damit sich eine Verbindung vor dem
        // Einschalten prüfen lässt (#109, Entscheid Markus 07.12.2026)
        $mailer = $connection->mailer();
        $temporary = ! $connection->is_active;
        if ($temporary) {
            Config::set('mail.mailers.'.$mailer, self::mailerConfig($connection));
        }
        try {
            Mail::mailer($mailer)->to($to)->send(new TestMail($connection->name));
        } catch (Throwable $e) {
            // Rohmeldung des Servers kann Adressen, Benutzernamen oder Teile der Mail enthalten: nur Grund, Art und Code
            $reason = TestMailFailure::of($e);
            Log::warning('Testmail fehlgeschlagen', ['connection' => $connection->id, 'reason' => $reason->value, 'exception' => $e::class, 'code' => $e->getCode()]);
            self::protocol('test_failed', $connection, ['reason' => $reason->value, 'error' => class_basename($e)]);
            $text = $connection->usesAccount() && $reason === TestMailFailure::SignIn
                ? 'Das Versandkonto ist bei Microsoft nicht oder nicht mehr angemeldet. Bitte neu anmelden.'
                : $reason->text($connection->provider);

            throw ProblemException::common(422, 'mail_test_failed', 'Die Testmail ging nicht durch. '.$text, errors: ['to' => [$text]]);
        } finally {
            if ($temporary) {
                Config::set('mail.mailers.'.$mailer, null);
                Mail::purge($mailer);
            }
        }
        $connection->verified_at = now();
        $connection->save();
        self::protocol('tested', $connection);
        if ($connection->is_default) {
            self::apply(force: true);
        }

        return $connection;
    }

    /** Ein echter Versand ist eingerichtet: Umgebung, oder Standard-Verbindung aktiv, geprüft und sendend. */
    public static function configured(): bool
    {
        self::apply();
        if (! self::locked()) {
            $default = self::default();
            if ($default === null || ! $default->verified() || $default->provider === 'log' || $default->signInRequired()) {
                return false;
            }
        }
        $from = (string) config('mail.from.address');

        return ! in_array((string) config('mail.default'), self::NOT_SENDING, true)
            && $from !== '' && ! str_ends_with($from, '@example.com');
    }

    /**
     * Angaben für die Systemseite des Moduls, ohne Zugangsdaten.
     *
     * @return array{locked: bool, configured: bool, default: string|null, connections: list<array<string, mixed>>, presets: array<string, array<string, mixed>>, microsoft: array{shared_app: bool, redirect_uri: string|null}, redirect: array{active: bool, to: string|null, allowed: list<string>}}
     */
    public static function overview(): array
    {
        $connections = self::locked() ? [] : self::all();

        return [
            'locked' => self::locked(),
            'configured' => self::configured(),
            'default' => self::locked() ? (string) config('mail.default') : self::default()?->id,
            'connections' => array_map(fn (MailConnection $c): array => $c->toPublicArray(), $connections),
            'presets' => self::presets(),
            'microsoft' => ['shared_app' => MicrosoftSignIn::sharedApp(), 'redirect_uri' => MicrosoftSignIn::redirectUri()],   // für das Formular (#695)
            'redirect' => MailRedirect::state(),   // Umleitung auf dev und test (#648)
        ];
    }

    /**
     * Aktive Verbindungen als Mailer in die Konfiguration übernehmen, die Standard-Verbindung als `mail.default` –
     * einmal je Anwendungsinstanz (nach Änderungen mit $force). Ohne Zugangsdaten. Mailer gelöschter oder inaktiver
     * Verbindungen fallen weg; ohne (geprüfte) Standard-Verbindung gilt wieder der Mailer aus der Umgebung (#117).
     */
    public static function apply(bool $force = false): void
    {
        if (! $force && app()->bound('eduksx.mail.applied')) {
            return;
        }
        app()->instance('eduksx.mail.applied', true);
        if (self::locked()) {
            return;
        }
        try {
            // vor der Migration: Tabelle zuerst nachsehen – eine fehlgeschlagene Abfrage bricht in PostgreSQL die
            // laufende Transaktion ab (#99, Tests ohne Tabelle mail_connections)
            if (! Schema::hasTable((new MailConnection)->getTable())) {
                return;
            }
            $connections = MailConnection::query()->where('is_active', true)->get();
        } catch (Throwable) {
            return;
        }

        // Ausgangslage aus der Umgebung einmal merken, dann jedes Mal von ihr aus aufbauen
        if (! app()->bound('eduksx.mail.environment_defaults')) {
            app()->instance('eduksx.mail.environment_defaults', [
                'mail.default' => config('mail.default'),
                'mail.from.address' => config('mail.from.address'),
                'mail.from.name' => config('mail.from.name'),
            ]);
        }
        /** @var array<string, mixed> $defaults */
        $defaults = app('eduksx.mail.environment_defaults');
        Config::set($defaults);
        foreach (array_keys((array) config('mail.mailers', [])) as $name) {
            if (str_starts_with((string) $name, self::MAILER_PREFIX)) {
                Config::set('mail.mailers.'.$name, null);
                if (app()->resolved('mail.manager')) {
                    Mail::purge((string) $name);
                }
            }
        }

        $requiresTest = (bool) config('eduksx.mail.default_requires_test', true);
        foreach ($connections as $connection) {
            Config::set('mail.mailers.'.$connection->mailer(), self::mailerConfig($connection));
            if ($connection->is_default && (! $requiresTest || $connection->verified())) {
                Config::set([
                    'mail.default' => $connection->mailer(),
                    'mail.from.address' => $connection->from_address,
                    'mail.from.name' => self::fromName($connection),
                ]);
            }
        }
    }

    /**
     * Mailer einer Verbindung, mit eigenem Absender: gilt auch, wenn sie (noch) nicht `mail.default` ist.
     *
     * @return array{transport: string, connection: string, from: array{address: string, name: string}}
     */
    private static function mailerConfig(MailConnection $connection): array
    {
        return ['transport' => 'eduksx', 'connection' => (string) $connection->id,
            'from' => ['address' => (string) $connection->from_address, 'name' => self::fromName($connection)]];
    }

    private static function fromName(MailConnection $connection): string
    {
        return (string) ($connection->from_name ?? '') !== '' ? (string) $connection->from_name : (string) config('app.name');
    }

    /** Bezeichnung der Verbindung zu einem Mailer `eduksx-<id>` (für das Mail-Protokoll), sonst der Mailer. */
    public static function labelForMailer(string $mailer): string
    {
        if (! str_starts_with($mailer, self::MAILER_PREFIX)) {
            return $mailer;
        }
        try {
            $name = MailConnection::query()->whereKey(substr($mailer, strlen(self::MAILER_PREFIX)))->value('name');
        } catch (Throwable) {
            $name = null;
        }

        return is_string($name) ? $name : $mailer;
    }

    /**
     * Sicherheitsprotokoll `mail.connection_<aktion>` (#117): nur ID, Anbieter und Angaben ohne Inhalte – nie Adressen,
     * Server, Benutzernamen oder Zugangsdaten. Ohne Tabelle des Sicherheitsprotokolls entfällt der Eintrag.
     *
     * @internal
     *
     * @param  array<string, mixed>  $details
     */
    public static function protocol(string $action, MailConnection $connection, array $details = []): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        SecurityLog::record('mail.connection_'.$action, null, ['connection_id' => $connection->id, 'provider' => $connection->provider] + $details);
    }

    /**
     * Anmeldung des Versandkontos übernehmen (#695). «Geprüft» bleibt: Ein anderes Konto, ein anderer Mandant oder eine andere App
     * gehen nur über update(), und das setzt es zurück.
     *
     * @internal nur {@see MicrosoftSignIn}
     */
    public static function connectAccount(MailConnection $connection, string $tenantId, #[\SensitiveParameter] string $refreshToken): void
    {
        self::assertUnlocked();
        try {
            $credentials = (array) $connection->getAttribute('credentials');
        } catch (DecryptException) {
            $credentials = [];   // APP_KEY gewechselt
            $connection->setRawAttributes(['credentials' => null] + $connection->getAttributes(), true);   // sonst scheitert der Vergleich beim Speichern
        }
        $connection->credentials = array_merge($credentials, ['refresh_token' => $refreshToken]);
        $connection->tenant_id ??= $tenantId;
        $connection->sign_in_required_at = null;
        $connection->save();
        OAuthTransport::forget($connection->id);
        self::protocol('signed_in', $connection);
        self::apply(force: true);
    }

    /** Anmeldung des Versandkontos entfernen (#695). Die App bleibt in Microsoft 365 eingetragen; dort widerruft sie ein Admin. */
    public static function disconnectAccount(string $id): MailConnection
    {
        self::assertUnlocked();
        $connection = self::find($id);
        if ($connection->usesAccount() && $connection->secret('refresh_token') !== '') {
            $rest = array_diff_key($connection->credentials ?? [], ['refresh_token' => '']);
            $connection->credentials = $rest === [] ? null : $rest;
            $connection->sign_in_required_at = null;
            $connection->verified_at = null;
            $connection->save();
            OAuthTransport::forget($connection->id);
            self::protocol('signed_out', $connection);
            self::apply(force: true);
        }

        return $connection;
    }

    /**
     * Von Microsoft erneuertes Refresh-Token ablegen (#695). Keine Änderung der Verbindung: ohne Historie und ohne neue `lock_version`,
     * sonst scheiterte ein offenes Formular. Nur, wenn die Zugangsdaten noch jene der Anfrage sind; eine neue Anmeldung geht vor.
     *
     * @internal nur der Transport
     */
    public static function renewSignIn(MailConnection $connection, #[\SensitiveParameter] string $refreshToken): void
    {
        $read = $connection->getRawOriginal('credentials');
        $connection->credentials = array_merge($connection->credentials ?? [], ['refresh_token' => $refreshToken]);
        self::unchanged($connection, $read)->update(['credentials' => $connection->getAttributes()['credentials']]);
    }

    /**
     * Microsoft nimmt die Anmeldung nicht mehr an (abgelaufen, widerrufen, Passwort geändert): einmal vermerken und protokollieren (#695).
     *
     * @internal nur der Transport
     */
    public static function signInExpired(MailConnection $connection): void
    {
        if (self::unchanged($connection, $connection->getRawOriginal('credentials'))->whereNull('sign_in_required_at')->update(['sign_in_required_at' => now()]) > 0) {
            self::protocol('sign_in_expired', $connection);
            event(new MicrosoftSignInExpired($connection->id));
        }
    }

    private static function unchanged(MailConnection $connection, mixed $credentials): Builder
    {
        return MailConnection::query()->whereKey($connection->id)->where('credentials', $credentials)->toBase();
    }

    private static function assertUnlocked(): void
    {
        if (self::locked()) {
            throw ProblemException::common(409, 'conflict', 'Der Versand ist auf dem Server über die Umgebung eingestellt und hier gesperrt.');
        }
    }

    /**
     * Server und Port einer SMTP-Verbindung für ein Formular des Moduls prüfen (#609), dieselbe Regel wie beim Speichern und beim Verbinden.
     * Ein Name, der sich noch nicht auflösen lässt, ist zulässig.
     *
     * @return array{host?: string, port?: string} Meldung je Feld; leer: in Ordnung
     */
    public static function serverProblems(string $host, int $port): array
    {
        return Transport\SmtpHost::problems($host, $port);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function validate(array $input, ?MailConnection $existing): array
    {
        $provider = (string) ($input['provider'] ?? $existing->provider ?? '');
        $input['provider'] = $provider;
        $has = fn (string $secret): bool => $existing !== null && $existing->provider === $provider && $existing->secret($secret) !== '';
        $email = ['email:rfc', 'max:190'];
        $account = $provider === 'microsoft' && ($input['auth_method'] ?? ($existing?->usesAccount() === true ? 'account' : 'app')) === 'account';
        if ($account) {
            $input['auth_method'] = 'account';
            if (! Schema::hasColumn((new MailConnection)->getTable(), 'auth_method')) {
                throw ProblemException::common(409, 'conflict', 'Für die Anmeldung mit Microsoft fehlt eine Migration (eduksx-mail-connection-migrations).');
            }
        }
        // eigene App-Registrierung verlangen, wenn der Betrieb keine stellt
        $ownApp = ! $account || ! MicrosoftSignIn::sharedApp() || ($input['client_id'] ?? '') !== '';

        $rules = [
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', Rule::in(self::logProviderAllowed() ? self::PROVIDERS : array_values(array_diff(self::PROVIDERS, ['log'])))],
            'from_address' => ['required', ...$email],
            'from_name' => ['nullable', 'string', 'max:100'],
            'reply_to' => ['nullable', ...$email],
            'signature' => ['nullable', 'string', 'max:5000'],
            'signature_format' => ['nullable', Rule::in(['text', 'html'])],
            'remove_secrets' => ['nullable', 'array'],
            'remove_secrets.*' => ['string'],
        ];
        $rules += match ($provider) {
            'smtp' => [
                'host' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
                'port' => ['required', 'integer'],
                'encryption' => ['required', Rule::in(self::ENCRYPTIONS)],
                'username' => ['nullable', 'string', 'max:190'],
                'password' => ['nullable', 'string', 'max:500'],
            ],
            'microsoft' => [
                'auth_method' => ['nullable', Rule::in(self::AUTH_METHODS)],
                // «common» und «consumers» liessen private Microsoft-Konten zu
                'tenant_id' => [$account ? 'nullable' : 'required', 'string', 'max:100', 'regex:/^[A-Za-z0-9.-]+$/', ...($account ? ['not_regex:/^(common|consumers)$/i'] : [])],
                'client_id' => [$ownApp ? 'required' : 'nullable', 'uuid'],
                'client_secret' => [$ownApp && ! $has('client_secret') ? 'required' : 'nullable', 'string', 'max:500'],
            ],
            'google' => [
                'service_account' => [$has('private_key') ? 'nullable' : 'required', 'string', 'max:10000', function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && $value !== '' && Transport\GmailTransport::parseServiceAccount($value) === null) {
                        $fail('Der Schlüssel des Dienstkontos (JSON) ist ungültig.');
                    }
                }],
            ],
            default => [],
        };

        $validator = Validator::make($input, $rules, [], [
            'name' => 'Bezeichnung', 'from_address' => 'Absender', 'reply_to' => 'Antwortadresse', 'host' => 'Server',
            'tenant_id' => 'Mandant', 'client_id' => 'Client-ID', 'client_secret' => 'Client-Secret',
            'service_account' => 'Schlüssel des Dienstkontos',
        ]);
        $validator->after(function (ValidatorInstance $validator) use ($provider, $input): void {
            if ($provider === 'smtp' && ! $validator->errors()->hasAny(['host', 'port'])) {
                foreach (self::serverProblems((string) $input['host'], (int) $input['port']) as $field => $problem) {
                    $validator->errors()->add($field, $problem);
                }
            }
        });
        /** @var array<string, mixed> $data */
        $data = $validator->validate();
        if (($data['signature_format'] ?? 'text') === 'html' && isset($data['signature']) && is_string($data['signature'])) {
            $data['signature'] = Signature::sanitize($data['signature']);
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private static function fill(MailConnection $connection, array $data): void
    {
        $provider = (string) $data['provider'];
        $smtp = $provider === 'smtp';
        $account = $provider === 'microsoft' && ($data['auth_method'] ?? null) === 'account';
        $tenant = (string) ($data['tenant_id'] ?? '');
        if ($account && ($tenant === '' || strtolower($tenant) === 'organizations')) {
            // leer: den bei der Anmeldung gemerkten Mandanten behalten, solange das Konto dasselbe bleibt
            $tenant = $connection->usesAccount() && $connection->from_address === strtolower((string) $data['from_address']) ? (string) $connection->tenant_id : '';
        }
        $connection->fill([
            'name' => $data['name'],
            'provider' => $provider,
            'host' => $smtp ? strtolower((string) $data['host']) : null,
            'port' => $smtp ? (int) $data['port'] : null,
            'encryption' => $smtp ? (string) $data['encryption'] : null,
            'username' => $smtp && ($data['username'] ?? '') !== '' ? (string) $data['username'] : null,
            'tenant_id' => $provider === 'microsoft' && $tenant !== '' ? $tenant : null,
            'client_id' => match ($provider) {
                'microsoft' => ($data['client_id'] ?? '') !== '' ? strtolower((string) $data['client_id']) : null,
                'google' => isset($data['service_account']) && is_string($data['service_account']) && $data['service_account'] !== ''
                    ? (Transport\GmailTransport::parseServiceAccount($data['service_account'])['client_email'] ?? null)
                    : $connection->client_id,
                default => null,
            },
            'from_address' => strtolower((string) $data['from_address']),
            'from_name' => ($data['from_name'] ?? '') !== '' ? (string) $data['from_name'] : null,
            'reply_to' => ($data['reply_to'] ?? '') !== '' ? strtolower((string) $data['reply_to']) : null,
            'signature' => ($data['signature'] ?? '') !== '' ? (string) $data['signature'] : null,
            'signature_format' => (string) ($data['signature_format'] ?? 'text'),
        ]);

        if ($account !== $connection->usesAccount()) {
            $connection->auth_method = $account ? 'account' : 'app';
        }
        // Eine Anmeldung gilt für dieses Konto, diesen Mandanten und diese App (#695)
        $signInVoid = ! $account || $connection->isDirty(['provider', 'auth_method', 'tenant_id', 'client_id', 'from_address']);

        // Zugangsdaten: nur die des Anbieters; leer = behalten, remove_secrets = entfernen
        $old = $connection->provider === $provider || ! $connection->exists ? ($connection->credentials ?? []) : [];
        $secrets = [];
        foreach (MailConnection::SECRETS[$provider] as $key) {
            $new = match ($key) {
                'private_key' => isset($data['service_account']) && is_string($data['service_account']) && $data['service_account'] !== ''
                    ? (Transport\GmailTransport::parseServiceAccount($data['service_account'])['private_key'] ?? '') : '',
                default => (string) ($data[$key] ?? ''),
            };
            $remove = in_array($key, (array) ($data['remove_secrets'] ?? []), true);
            if (($key === 'refresh_token' && $signInVoid) || ($key === 'client_secret' && $account && $connection->client_id === null)) {
                continue;
            }
            $value = $remove ? '' : ($new !== '' ? $new : (string) ($old[$key] ?? ''));
            if ($value !== '') {
                $secrets[$key] = $value;
            }
        }
        $current = $connection->credentials ?? [];
        if ($secrets !== $current) {
            $connection->credentials = $secrets === [] ? null : $secrets;
        }
        if (! isset($secrets['refresh_token']) && ($connection->getAttributes()['sign_in_required_at'] ?? null) !== null) {
            $connection->sign_in_required_at = null;   // ohne Token gilt ohnehin «nicht angemeldet»
        }
    }
}
