<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Ident ungültig eingetragen (#474): Sperren, Lösen und Löschen gehen weiter, Sperren gelten, die Anmeldung bleibt aus. */
final class InvalidIdentProviderTest extends BesideIdentTestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function settings(): array
    {
        $ident = ['kind' => 'ident', 'issuer' => self::ISSUER, 'client_id' => 'client-1'];

        return [
            'Adresse ungültig' => [['eduksx.federation.providers.ident.issuer' => 'ident.example.test']],
            'zwei Anbieter der Art ident' => [['eduksx.federation.providers.ident' => $ident, 'eduksx.federation.providers.zweiter' => [...$ident, 'issuer' => 'https://zwei.example.test']]],
        ];
    }

    private static function lockedByIdent(string $subject): void
    {
        $now = now('UTC')->startOfSecond();
        DB::table('access_state_entries')->insert(['id' => (string) Str::uuid7(), 'source' => 'ident', 'organization_id' => self::ORG, 'kind' => 'account', 'entry_id' => $subject,
            'effect' => 'locked', 'security_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('settings')]
    public function test_lock_unlink_and_delete_still_work(array $settings): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(new Identity(provider: 'google', issuer: 'https://accounts.google.com', subject: 'g-1'), self::STAFF);
        self::lockedByIdent('sub-1');
        self::lockedByIdent('g-1');
        config($settings);
        Log::spy();

        // Sperren gelten weiter, unter beiden Kennungen; ein anderer Anbieter ist nie Ident
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'sub-1'));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::STAFF));
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::ADMIN);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::ADMIN));
        $this->assertTrue(LocalStanding::isLinked(self::PERSON));   // keine lokalen Rollen wegen der Einstellung (MX5)
        $this->assertFalse(LocalStanding::isLinked(self::STAFF));

        // Auskunft: nur die Angabe selbst, mit Hinweis
        $this->assertSame(['account' => self::PERSON, 'subjects' => [self::PERSON], 'linked' => false, 'ambiguous' => false], IdentAccounts::of(self::PERSON));

        // Lösen behält die Sperre, Löschen geht
        $this->assertSame(1, IdentityLinks::unlink(self::identity()));
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        IdentityLinks::link(self::identity('sub-7'), self::ADMIN2);
        $this->assertSame(1, IdentityLinks::forgetAccount(self::ADMIN2));

        // sichtbar im Betriebsprotokoll, ohne Einzelheiten; die Anmeldung weist weiter ab
        Log::shouldHaveReceived('warning')->with('eduksx.federation.provider_invalid', ['provider' => array_key_last(array_filter((array) config('eduksx.federation.providers'), fn (array $p): bool => $p['kind'] !== 'google'))]);
        $this->expectException(InvalidArgumentException::class);
        Federation::provider('ident');
    }

    /**
     * Lösen durch die Person oder die Kontoverwaltung; was vorher galt, ruht danach (MX6).
     *
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('settings')]
    public function test_unlink_through_the_account_pages(array $settings): void
    {
        foreach ([self::PERSON => 'sub-1', self::ADMIN2 => 'sub-2', self::STAFF => 'sub-3'] as $account => $subject) {
            IdentityLinks::link(self::identity($subject), $account);
        }
        IdentityLinks::link(new Identity(provider: 'google', issuer: 'https://accounts.google.com', subject: 'g-1'), self::PERSON);
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');   // Bestand, noch nicht als ruhend vermerkt
        config($settings);

        // der tägliche Lauf schreibt das Ruhen wegen der Einstellung nicht fest; wirksam ist die Zuweisung trotzdem nicht
        DormantAssignments::run();
        $this->assertNull(DB::table('access_assignments')->where('id', $id)->value('dormant_at'));
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));

        $request = $this->signedIn(self::PERSON);
        StepUp::confirmed($request);
        LinkManagement::unlinkOwn($request, 'ident');
        $this->assertSame(['https://accounts.google.com'], DB::table(Federation::TABLE)->where('account_id', self::PERSON)->pluck('issuer')->all());
        $this->assertNotNull(DB::table('access_assignments')->where('id', $id)->value('dormant_at'));
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));

        $request = $this->signedIn(self::ADMIN);
        StepUp::confirmed($request);
        $links = LinkManagement::links($request, self::ADMIN2);
        $this->assertSame('ident', $links[0]['provider']);
        LinkManagement::unlinkFor($request, $links[0]['id']);
        $this->assertFalse(DB::table(Federation::TABLE)->where('account_id', self::ADMIN2)->exists());
    }

    /** Ein ungültiger anderer Anbieter wird nie mit Ident verwechselt. */
    public function test_invalid_other_provider_is_not_ident(): void
    {
        config(['eduksx.federation.providers.google.client_id' => '', 'eduksx.federation.providers.ident.issuer' => 'ident.example.test']);
        $this->assertFalse(IdentAccounts::isIdentIssuer('https://accounts.google.com'));
        $this->assertTrue(IdentAccounts::isIdentIssuer(self::ISSUER));
        $tenant = '0193a1b2-0000-4000-8000-0000000000aa';
        $this->assertSame('https://login.microsoftonline.com/'.$tenant.'/v2.0', IdentAccounts::writtenIssuer(['kind' => 'entra', 'tenant_id' => strtoupper($tenant)]));
        $this->assertNull(IdentAccounts::writtenIssuer(['kind' => 'entra']));
    }

    /** Ein unvollständiges Ruheregister entsteht nie: Der Schritt bricht ab. */
    public function test_rest_register_needs_valid_settings(): void
    {
        $path = sys_get_temp_dir().'/eduksx-ruhe-'.bin2hex(random_bytes(4));
        config(['eduksx.rest_register.key' => ErasureRegister::generateKey(), 'eduksx.rest_register.path' => $path, 'eduksx.federation.providers.ident.issuer' => 'ident.example.test']);
        try {
            RestRegister::initialize();
            $this->fail('Erwartet: abgebrochen.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Aussteller', $e->getMessage());
        } finally {
            File::deleteDirectory($path);
        }
    }
}
