<?php

namespace EduKSX\Core\Tests\Feature\Events;

use EduKSX\Core\Events\IdentAccountStatusClient;
use EduKSX\Core\Events\IdentReconciliationFailed;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/** Aufruf des Statusdienstes von Ident: Einrichtung, Grenzen, Fehlertexte (Core #377, Mutationstests). Alles erfunden. */
final class IdentAccountStatusClientTest extends TestCase
{
    private const ISSUER = 'https://ident.example.test';

    private const ORG = '0193a1b2-0000-7000-8000-0000000b0001';

    private const STATE = '0193a1b2-0000-7000-8000-00000000d001';

    /** @var ?\Closure(HttpRequest): mixed */
    private ?\Closure $responder = null;

    protected function setUp(): void
    {
        parent::setUp();
        // ein einziges Fake: weitere Http::fake()-Aufrufe kämen nach dem ersten nie zum Zug
        Http::fake(fn (HttpRequest $request) => ($this->responder ?? $this->ok(...))($request));
        config([
            'eduksx.ident_reconciliation.ident_url' => null,
            'eduksx.ident_reconciliation.token' => null,
            'eduksx.access_state.ident_url' => null,
            'eduksx.access_state.token' => null,
        ]);
    }

    /** @param  list<array{subject: string, organization_id: string}>|null  $pairs */
    private static function failure(?array $pairs = null): IdentReconciliationFailed
    {
        try {
            IdentAccountStatusClient::status(self::ISSUER, $pairs ?? [['subject' => 'sub-0001', 'organization_id' => self::ORG]]);
        } catch (IdentReconciliationFailed $e) {
            return $e;
        }
        self::fail('nicht abgewiesen');
    }

    private function ok(HttpRequest $request): mixed
    {
        return Http::response([
            'issuer' => self::ISSUER,
            'state_id' => self::STATE,
            'generated_at' => '2026-12-18T02:00:00Z',
            'accounts' => array_map(fn (array $pair): array => $pair + ['status' => 'active'], $request->data()['accounts']),
        ]);
    }

    public function test_configured_needs_both_address_and_token(): void
    {
        $this->assertFalse(IdentAccountStatusClient::configured());

        config(['eduksx.ident_reconciliation.ident_url' => 'https://ident.example.test']);
        $this->assertFalse(IdentAccountStatusClient::configured(), 'nur die Adresse');

        config(['eduksx.ident_reconciliation.ident_url' => null, 'eduksx.ident_reconciliation.token' => 'dienst-token-erfunden-0123456789']);
        $this->assertFalse(IdentAccountStatusClient::configured(), 'nur das Token');

        config(['eduksx.ident_reconciliation.ident_url' => 'https://ident.example.test']);
        $this->assertTrue(IdentAccountStatusClient::configured());
    }

    public function test_address_must_be_https(): void
    {
        config(['eduksx.ident_reconciliation.token' => 'dienst-token-erfunden-0123456789', 'eduksx.ident_reconciliation.ident_url' => 'http://ident.example.test']);
        $this->assertFalse(IdentAccountStatusClient::configured());

        config(['eduksx.ident_reconciliation.ident_url' => 'ident.example.test']);
        $this->assertFalse(IdentAccountStatusClient::configured());
    }

    public function test_empty_string_counts_as_not_set_and_falls_back(): void
    {
        config([
            'eduksx.ident_reconciliation.ident_url' => '',
            'eduksx.access_state.ident_url' => 'https://sperrstand.example.test',
            'eduksx.ident_reconciliation.token' => '',
            'eduksx.access_state.token' => 'sperrstand-token-erfunden-0123',
        ]);

        $this->assertTrue(IdentAccountStatusClient::configured());
        $this->assertSame('access_state', IdentAccountStatusClient::tokenSource());

        config(['eduksx.access_state.token' => '']);
        $this->assertSame('none', IdentAccountStatusClient::tokenSource());
        $this->assertFalse(IdentAccountStatusClient::configured());
    }

    public function test_own_address_and_token_win_over_those_of_the_access_state(): void
    {
        config([
            'eduksx.ident_reconciliation.ident_url' => 'https://eigen.example.test/',
            'eduksx.access_state.ident_url' => 'https://sperrstand.example.test',
            'eduksx.ident_reconciliation.token' => 'eigenes-token-erfunden-0123456789',
            'eduksx.access_state.token' => 'sperrstand-token-erfunden-0123',
        ]);

        IdentAccountStatusClient::status(self::ISSUER, [['subject' => 'sub-0001', 'organization_id' => self::ORG]]);

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://eigen.example.test/api/v1/accounts/status'
            && $request->hasHeader('Authorization', 'Bearer eigenes-token-erfunden-0123456789'));
    }

    public function test_fallback_to_access_state_address_without_double_slash(): void
    {
        config(['eduksx.access_state.ident_url' => 'https://sperrstand.example.test//', 'eduksx.access_state.token' => 'sperrstand-token-erfunden-0123']);

        $response = IdentAccountStatusClient::status(self::ISSUER, [['subject' => 'sub-0001', 'organization_id' => self::ORG]]);

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://sperrstand.example.test/api/v1/accounts/status'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer sperrstand-token-erfunden-0123')
            && $request->data() === ['issuer' => self::ISSUER, 'accounts' => [['subject' => 'sub-0001', 'organization_id' => self::ORG]]]);
        $this->assertSame(self::ISSUER, $response['issuer']);
        $this->assertSame(self::STATE, $response['state_id']);
        $this->assertSame([['subject' => 'sub-0001', 'organization_id' => self::ORG, 'status' => 'active']], $response['accounts']);
    }

    public function test_missing_setup_names_the_reason_and_sends_nothing(): void
    {
        config(['eduksx.ident_reconciliation.ident_url' => 'https://ident.example.test']);
        $e = self::failure();
        $this->assertSame('not_configured', $e->reason, 'Adresse da, Token fehlt');
        $this->assertSame('Ident: Adresse (https) oder Dienst-Token fehlt (eduksx.ident_reconciliation).', $e->getMessage());

        config(['eduksx.ident_reconciliation.ident_url' => null, 'eduksx.ident_reconciliation.token' => 'dienst-token-erfunden-0123456789']);
        $this->assertSame('not_configured', self::failure()->reason, 'Token da, Adresse fehlt');
        Http::assertNothingSent();
    }

    public function test_request_limits_are_checked_before_sending(): void
    {
        config(['eduksx.ident_reconciliation.ident_url' => 'https://ident.example.test', 'eduksx.ident_reconciliation.token' => 'dienst-token-erfunden-0123456789']);

        $e = self::failure([]);
        $this->assertSame('request_invalid', $e->reason);
        $this->assertSame('Bestandsabgleich: Die Anfrage entspricht nicht spec/v2/account-status-request.', $e->getMessage());
        $this->assertSame('request_invalid', self::failure([['subject' => 'sub-0001', 'organization_id' => 'keine-uuid']])->reason);
        $this->assertSame('request_invalid', self::failure(self::pairs(501))->reason);
        Http::assertNothingSent();
    }

    public function test_exactly_500_pairs_are_allowed(): void
    {
        config(['eduksx.ident_reconciliation.ident_url' => 'https://ident.example.test', 'eduksx.ident_reconciliation.token' => 'dienst-token-erfunden-0123456789']);

        $response = IdentAccountStatusClient::status(self::ISSUER, self::pairs(500));

        $this->assertCount(500, $response['accounts']);
        Http::assertSentCount(1);
    }

    public function test_error_texts_name_status_and_class_but_no_content(): void
    {
        config(['eduksx.ident_reconciliation.ident_url' => 'https://ident.example.test', 'eduksx.ident_reconciliation.token' => 'dienst-token-erfunden-0123456789']);

        $this->responder = fn () => Http::response(['title' => 'sub-0001 geheim'], 503);
        $e = self::failure();
        $this->assertSame('unreachable', $e->reason);
        $this->assertSame('Ident: Antwort 503.', $e->getMessage());

        $this->responder = fn () => Http::response('', 204);
        $this->assertSame('Ident: Antwort 204.', self::failure()->getMessage(), 'nur 200 gilt');

        $this->responder = fn () => throw new ConnectionException('sub-0001 Verbindung');
        $e = self::failure();
        $this->assertSame('unreachable', $e->reason);
        $this->assertSame('Ident: nicht erreichbar (ConnectionException).', $e->getMessage());
    }

    public function test_invalid_answers_are_refused(): void
    {
        config(['eduksx.ident_reconciliation.ident_url' => 'https://ident.example.test', 'eduksx.ident_reconciliation.token' => 'dienst-token-erfunden-0123456789']);

        $this->responder = fn () => Http::response('[1,2]');
        $e = self::failure();
        $this->assertSame('invalid', $e->reason);
        $this->assertSame('Ident: Die Antwort entspricht nicht spec/v2/account-status.', $e->getMessage());

        $this->responder = fn () => Http::response(['issuer' => self::ISSUER]);
        $this->assertSame('invalid', self::failure()->reason, 'ein Objekt, aber nicht nach Schema');

        $this->responder = fn () => Http::response('kein json');
        $this->assertSame('invalid', self::failure()->reason);
    }

    /** @return list<array{subject: string, organization_id: string}> */
    private static function pairs(int $n): array
    {
        $pairs = [];
        for ($i = 1; $i <= $n; $i++) {
            $pairs[] = ['subject' => 'sub-'.$i, 'organization_id' => self::ORG];
        }

        return $pairs;
    }
}
