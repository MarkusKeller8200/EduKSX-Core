<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\ProcessingRestrictionRefused;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Aufhebung einer Einschränkung neben Ident: Antrag und Bestätigung aus verschiedenen Quellen (RO15, MX14; #478). Nur erfundene Konten. */
final class RestrictionSourcesTest extends BesideIdentTestCase
{
    private const RECORD = '0193a1b2-0000-7000-8000-0000000000e1';

    private const SCOPES = ['class' => ['class-3a']];

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/processing-restrictions');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $access = (array) $app['config']->get('eduksx.access');
        $access['abilities']['pupils.read'] = [...$access['abilities']['terms.read'], 'scope_types' => ['organization', 'site', 'level', 'class'], 'label' => 'Lernende lesen'];
        $access['abilities']['pupils.restrict_processing'] = [...$access['abilities']['terms.read'], 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
            'step_up' => true, 'scope_types' => ['organization', 'site', 'level', 'class'], 'label' => 'Bearbeitung von Lernenden einschränken'];
        $access['roles']['restrictor'] = ['pupils.restrict_processing', 'pupils.read'];
        $access['function_roles'] = [...$access['function_roles'], 'governance.subject_access' => ['restrictor'], 'board.president' => ['reader']];
        $app['config']->set('eduksx.access', $access);
    }

    private function local(string $account): Request
    {
        $request = $this->signedIn($account);
        $request->session()->put(StepUp::SESSION, now()->getTimestamp());

        return $request;
    }

    private function localClaim(string $account): RoleClaim
    {
        $claim = AccessSession::roleClaim($this->local($account), self::ORG, $account, now()->getTimestamp());
        $this->assertNotNull($claim);

        return $claim;
    }

    private function identClaim(string $subject, string $role, string $sourceRole): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($claims['eduksx_platform']);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => $subject, 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now];
        $claims['eduksx_orgs'] = [['id' => self::ORG, 'name' => 'Schule Beispiel']];
        $claims['eduksx_roles'] = [...$claims['eduksx_roles'], 'organization_id' => self::ORG, 'version' => '1', 'actor' => 'person', 'modules' => ['glossary' => [
            ['role' => $role, 'scopes' => ['organization' => self::ORG], 'inherited' => false, 'assignment' => 'i-1', 'source_role' => $sourceRole]]]];
        $claim = RoleClaim::read($claims, 'glossary', self::ORG, 'client-1', CarbonImmutable::now());
        $this->signedIn(self::STAFF, 'ident')->attributes->set(AccessGates::ROLE_CLAIM, $claim);

        return $claim;
    }

    private static function denied(callable $step): string
    {
        try {
            $step();
        } catch (ProcessingRestrictionRefused $e) {
            return $e->problems[0];
        }
        self::fail('Erwartet: abgewiesen.');
    }

    private static function lastDetails(): string
    {
        return (string) DB::table(SecurityLog::table())->where('action', 'access.processing.lift_confirmed')->orderByDesc('id')->value('details');
    }

    /** Wer lokal beantragt und danach über Ident handelt, bestätigt trotzdem nie den eigenen Antrag. */
    public function test_own_request_stays_own_after_linking(): void
    {
        self::insert(self::ORG, self::ADMIN, 'governance.subject_access');
        $id = ProcessingRestrictions::restrict($this->localClaim(self::ADMIN), 'pupils', self::RECORD, self::SCOPES, 'DS-2026-031', '2027-03-01');
        ProcessingRestrictions::requestLift($this->localClaim(self::ADMIN), $id, self::SCOPES);
        self::synced(self::ORG);   // Ident führt die Organisation neu
        IdentityLinks::link(self::identity(), self::ADMIN);

        $this->assertStringContainsString('eigenen Antrag', self::denied(fn () => ProcessingRestrictions::confirmLift($this->identClaim('sub-1', 'restrictor', 'governance.subject_access'), $id, self::SCOPES)));
        // auch sonst niemand: Ohne Verknüpfung wäre nicht erkennbar, ob es dieselbe Person ist; ein neuer Antrag geht
        $other = fn (string $subject): RoleClaim => $this->identClaim($subject, 'restrictor', 'governance.subject_access');
        $this->assertStringContainsString('neu stellen', self::denied(fn () => ProcessingRestrictions::confirmLift($other('sub-2'), $id, self::SCOPES)));
        ProcessingRestrictions::rejectLift($other('sub-2'), $id, self::SCOPES);
        ProcessingRestrictions::requestLift($other('sub-1'), $id, self::SCOPES);
        ProcessingRestrictions::confirmLift($other('sub-2'), $id, self::SCOPES);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** Das Schulpräsidium bestätigt nur, wenn die Besetzung bekannt ist: nicht über die Quelle hinweg, ohne Anfrage an Ident. */
    public function test_president_does_not_confirm_across_sources(): void
    {
        Http::fake();
        self::insert(self::ORG, self::ADMIN, 'governance.subject_access');
        self::insert(self::ORG, self::PERSON, 'board.president');

        // lokal beantragt, Präsidium über Ident
        $id = ProcessingRestrictions::restrict($this->localClaim(self::ADMIN), 'pupils', self::RECORD, self::SCOPES, 'DS-2026-031', '2027-03-01');
        ProcessingRestrictions::requestLift($this->localClaim(self::ADMIN), $id, self::SCOPES);
        self::synced(self::ORG);   // Ident führt die Organisation neu
        self::denied(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, $this->identClaim('sub-9', 'reader', 'board.president')));
        $this->assertStringContainsString('"staffing":"requester"', self::lastDetails());
        config(['eduksx.access_state.local_with_ident' => false]);   // auch, wenn der lokale Teil inzwischen aus ist
        self::denied(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, $this->identClaim('sub-9', 'reader', 'board.president')));
        config(['eduksx.access_state.local_with_ident' => true]);
        Http::assertNothingSent();

        // über Ident beantragt, Präsidium lokal
        ProcessingRestrictions::rejectLift($this->identClaim('sub-2', 'restrictor', 'governance.subject_access'), $id, self::SCOPES);
        ProcessingRestrictions::requestLift($this->identClaim('sub-2', 'restrictor', 'governance.subject_access'), $id, self::SCOPES);
        $request = $this->local(self::PERSON);
        self::denied(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, self::PERSON, $request));   // lokale Zuweisung ruht, seit Ident führt (MX9)
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** Eine Konto-ID in Grossschrift ist dieselbe Person. */
    public function test_own_request_ignores_the_case_of_a_uuid(): void
    {
        $upper = 'ABCDEF00-0000-4000-8000-00000000000A';
        self::insert(self::ORG, $upper, 'governance.subject_access');
        $id = ProcessingRestrictions::restrict($this->localClaim($upper), 'pupils', self::RECORD, self::SCOPES, 'DS-2026-031', '2027-03-01');
        ProcessingRestrictions::requestLift($this->localClaim($upper), $id, self::SCOPES);
        DB::table('processing_restrictions')->update(['lift_requested_by_id' => $upper]);   // Bestand vor der Kleinschrift
        $this->assertStringContainsString('eigenen Antrag', self::denied(fn () => ProcessingRestrictions::confirmLift($this->localClaim($upper), $id, self::SCOPES)));
    }

    /** Auch umgekehrt: über Ident beantragt, danach ohne Anschluss lokal bestätigt. */
    public function test_own_request_stays_own_after_disconnecting(): void
    {
        self::synced(self::ORG);
        $claim = fn (): RoleClaim => $this->identClaim('sub-1', 'restrictor', 'governance.subject_access');
        $id = ProcessingRestrictions::restrict($claim(), 'pupils', self::RECORD, self::SCOPES, 'DS-2026-031', '2027-03-01');
        ProcessingRestrictions::requestLift($claim(), $id, self::SCOPES);
        IdentityLinks::link(self::identity(), self::ADMIN);
        config(['eduksx.access_state.ident_url' => null]);
        self::insert(self::ORG, self::ADMIN, 'governance.subject_access');
        $this->assertStringContainsString('eigenen Antrag', self::denied(fn () => ProcessingRestrictions::confirmLift($this->localClaim(self::ADMIN), $id, self::SCOPES)));
    }
}
