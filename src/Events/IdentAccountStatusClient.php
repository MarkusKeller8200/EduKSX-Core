<?php

namespace EduKSX\Core\Events;

use EduKSX\Core\Spec\Schemas;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Bestandsabgleich (Core #310): `POST /api/v1/accounts/status` bei Ident (EduKSX-Architektur
 * `docs/KONZEPT-BESTANDSABGLEICH.md` §4.1, `spec/v2/account-status-request` und `spec/v2/account-status`). `POST`, damit
 * Subjekte nie in Adressen und Zugriffsprotokollen stehen (BA2). Angemeldet wird mit dem Dienst-Token der Instanz und
 * dem Scope `ident:accounts.status` (BA5): `eduksx.ident_reconciliation.token`, sonst das Token des Sperrstands
 * (`eduksx.access_state.token`), das dann diesen Scope zusätzlich tragen muss (Auflage C6).
 *
 * Anfrage und Antwort werden gegen ihr Schema geprüft. Fehlertexte nennen nie ein Subjekt, nie den Inhalt der Antwort
 * und nie das Token (BA11); Ident antwortet vollständig oder gar nicht, eine Teilantwort gibt es nicht.
 *
 * @internal
 */
final class IdentAccountStatusClient
{
    /** Sekunden bis zum Abbruch eines Aufrufs. */
    public const TIMEOUT = 20;

    /** Höchstzahl der Paare je Aufruf (Schema). */
    public const MAX_PAIRS = 500;

    public static function configured(): bool
    {
        return self::baseUrl() !== null && self::token() !== null;
    }

    /** Herkunft des Tokens für die Systemprüfung: eigenes Token, Rückfall auf das des Sperrstands oder keines. */
    public static function tokenSource(): string
    {
        if (self::configValue('eduksx.ident_reconciliation.token') !== null) {
            return 'own';
        }

        return self::configValue('eduksx.access_state.token') !== null ? 'access_state' : 'none';
    }

    /**
     * Stand der Paare abfragen. Gibt die geprüfte Antwort zurück (`spec/v2/account-status`).
     *
     * @param  list<array{subject: string, organization_id?: string}>  $pairs  1 bis 500, jedes Paar einmal
     * @return array{issuer: string, state_id: string, generated_at: string, accounts: list<array{subject: string, organization_id?: string, status: string}>}
     *
     * @throws IdentReconciliationFailed
     */
    public static function status(string $issuer, array $pairs): array
    {
        $base = self::baseUrl();
        $token = self::token();
        if ($base === null || $token === null) {
            throw new IdentReconciliationFailed('not_configured', 'Ident: Adresse (https) oder Dienst-Token fehlt (eduksx.ident_reconciliation).');
        }
        $request = ['issuer' => $issuer, 'accounts' => $pairs];
        $encoded = json_decode((string) json_encode($request));
        if ($pairs === [] || count($pairs) > self::MAX_PAIRS || Schemas::errors('account-status-request', $encoded, 'v2') !== []) {
            throw new IdentReconciliationFailed('request_invalid', 'Bestandsabgleich: Die Anfrage entspricht nicht spec/v2/account-status-request.');
        }
        try {
            $response = Http::withToken($token)->acceptJson()->asJson()->timeout(self::TIMEOUT)->connectTimeout(5)->withoutRedirecting()
                ->post("{$base}/api/v1/accounts/status", $request);
        } catch (Throwable $e) {
            throw new IdentReconciliationFailed('unreachable', 'Ident: nicht erreichbar ('.class_basename($e).').');
        }
        if ($response->status() === 422 && $response->json('code') === 'account_form_not_allowed') {
            throw new IdentReconciliationFailed('form_not_allowed', 'Ident: Diese Form der Abfrage (mit oder ohne Organisation) ist für die Instanz nicht hinterlegt.');
        }
        if ($response->status() !== 200) {
            throw new IdentReconciliationFailed('unreachable', 'Ident: Antwort '.$response->status().'.');
        }
        $data = json_decode($response->body());
        if (! is_object($data) || Schemas::errors('account-status', $data, 'v2') !== []) {
            throw new IdentReconciliationFailed('invalid', 'Ident: Die Antwort entspricht nicht spec/v2/account-status.');
        }

        /** @var array{issuer: string, state_id: string, generated_at: string, accounts: list<array{subject: string, organization_id?: string, status: string}>} */
        return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function baseUrl(): ?string
    {
        $url = self::configValue('eduksx.ident_reconciliation.ident_url') ?? self::configValue('eduksx.access_state.ident_url');

        return $url !== null && str_starts_with($url, 'https://') ? rtrim($url, '/') : null;
    }

    private static function token(): ?string
    {
        return self::configValue('eduksx.ident_reconciliation.token') ?? self::configValue('eduksx.access_state.token');
    }

    private static function configValue(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
