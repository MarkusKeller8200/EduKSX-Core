<?php

namespace EduKSX\Core\Access;

use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\PasswordRules;
use EduKSX\Core\Auth\Totp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\EmergencyAccess;
use EduKSX\Core\Federation\EmergencyAccounts;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Notfallkonten anlegen, zurücksetzen, sperren und entfernen (KONZEPT-ANMELDUNG NK1–NK4, #352), nur für `eduksx:notfallkonto`.
 *
 * Wo der Core die feste Plattformrolle führt ({@see EmergencyRole}), gehört sie dazu: Zurücksetzen, Sperren und Entfernen entziehen sie
 * zuerst, damit eine zurückgespielte Sicherung frühere Zugangsdaten nur ohne Recht zurückbringt; Anlegen und Zurücksetzen setzen sie neu.
 *
 * @internal
 */
final class EmergencyAccountSetup
{
    /** Reservierte Endung (RFC 2606): Dorthin geht nie eine Mail. */
    private const LOGIN_DOMAIN = 'notfall.invalid';

    /** @return list<string> Gründe, aus denen sich kein Konto anlegen oder zurücksetzen lässt */
    public static function problems(): array
    {
        return array_values(array_filter([
            Federation::accounts() instanceof EmergencyAccounts ? null : 'Das Modul führt seine Notfallkonten nicht über den Core (EmergencyAccounts).',
            SecurityLog::installed() ? null : 'Das Sicherheitsprotokoll fehlt; bitte die Migrationen ausführen.',
            EmergencyAccess::contactsReady() ? null : 'EDUKSX_EMERGENCY_CONTACTS braucht zwei verschiedene Funktionsadressen, mit Komma getrennt.',
            ...EmergencyRole::problems(),
        ]));
    }

    /**
     * Neue Zugangsdaten, noch nicht gespeichert. Der Anmeldename ist zufällig, damit ihn niemand errät und durch Fehlversuche sperrt.
     *
     * @return array{login: string, password: string, secret: string}
     */
    public static function credentials(int $number): array
    {
        do {
            $password = Str::password(24, true, true, false);
        } while (PasswordRules::isBlocked($password));

        return ['login' => 'notfall-'.$number.'-'.Str::lower(Str::random(10)).'@'.self::LOGIN_DOMAIN, 'password' => $password, 'secret' => Totp::secret()];
    }

    public static function find(int $number): ?Authenticatable
    {
        return self::accounts()->emergencyAccount($number);
    }

    /**
     * Anlegen oder zurücksetzen, nachdem der erste Code aus der App stimmt.
     *
     * @param  array{login: string, password: string, secret: string}  $credentials
     *
     * @throws AssignmentRefused
     */
    public static function store(int $number, #[\SensitiveParameter] array $credentials, int $totpStep, string $reference): void
    {
        $problems = [...self::problems(), ...self::referenceProblems($number, $reference)];
        if ($problems === []) {
            $problems = self::linkProblems($number);
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }
        $accounts = self::accounts();
        DB::transaction(function () use ($accounts, $number, $credentials, $totpStep, $reference): void {
            $before = $accounts->emergencyAccount($number);
            if ($before !== null) {
                if (EmergencyRole::applies()) {   // sonst wirkt sie ohnehin nicht, und Zurücksetzen geht im Notfall immer
                    EmergencyRole::withdraw((string) $before->getAuthIdentifier(), $reference);
                }
                Passkeys::forgetAccount((string) $before->getAuthIdentifier());
            }
            $id = (string) $accounts->storeEmergencyAccount($number, $credentials['login'], $credentials['password'], $credentials['secret'], $totpStep)->getAuthIdentifier();
            $stored = $accounts->emergencyAccount($number);
            if ($stored === null || (string) $stored->getAuthIdentifier() !== $id || ($before !== null && (string) $before->getAuthIdentifier() !== $id)
                || EmergencyAccess::problem($accounts, $number) !== null) {
                throw new LogicException('Notfallkonto '.$number.': Das Modul hat das Konto nicht vollständig gespeichert.');
            }
            if (EmergencyRole::applies()) {
                EmergencyRole::set($id, $reference);
            }
            EmergencyAccess::record($number, $id, $before === null ? 'created' : 'reset', reference: $reference);
        });
    }

    /**
     * Sperren geht immer, auch ohne Funktionsadressen. Die Rolle wird danach entzogen.
     *
     * @return bool false: Die Rolle besteht weiter; sie wirkt nicht, solange das Konto gesperrt ist
     */
    public static function lock(int $number, Authenticatable $account, string $reference): bool
    {
        $id = (string) $account->getAuthIdentifier();
        self::assertReference($number, $reference);
        DB::transaction(fn () => self::accounts()->lockEmergencyAccount($account));
        EmergencyAccess::record($number, $id, 'locked', reference: $reference);   // nach der Sperre: ein gestörtes Protokoll hebt sie nicht auf
        try {
            EmergencyRole::withdraw($id, $reference);

            return true;
        } catch (Throwable $e) {
            report($e);
            try {
                if (SecurityLog::installed()) {
                    SecurityLog::step('breakglass.role_kept', ['type' => 'account', 'id' => $id], 'failed', null, ['number' => $number], $reference, new Actor('console'));
                }
            } catch (Throwable $failed) {   // gesperrt ist das Konto schon; der Befehl meldet die stehen gebliebene Rolle
                Log::critical('eduksx.emergency.not_logged', ['event' => 'role_kept', 'number' => $number, 'exception' => $failed::class]);
            }

            return false;
        }
    }

    /** Löschen: Die Rolle endet zuerst, sonst bliebe sie ohne Konto zurück. */
    public static function remove(int $number, Authenticatable $account, string $reference): void
    {
        self::assertReference($number, $reference);
        DB::transaction(function () use ($number, $account, $reference): void {
            $id = (string) $account->getAuthIdentifier();
            EmergencyRole::withdraw($id, $reference);
            EmergencyAccess::record($number, $id, 'removed', reference: $reference);
            self::accounts()->removeEmergencyAccount($account);
        });
    }

    /** @return list<string> Vor dem Zurücksetzen, bevor Zugangsdaten erscheinen */
    public static function linkProblems(int $number): array
    {
        $account = self::find($number);

        return $account !== null && IdentityLinks::isLinked((string) $account->getAuthIdentifier()) ? ['Dieses Notfallkonto ist mit dem Anmeldedienst verknüpft. Bitte zuerst die Verknüpfung lösen.'] : [];
    }

    /** @return list<string> */
    public static function referenceProblems(int $number, string $reference): array
    {
        return array_values(array_filter([
            in_array($number, EmergencyAccess::NUMBERS, true) ? null : 'Nummer: 1 oder 2.',
            preg_match(PlatformAssignments::REFERENCE_PATTERN, $reference) === 1 ? null : '--auftrag: '.PlatformAssignments::REFERENCE_HINT,
        ]));
    }

    private static function assertReference(int $number, string $reference): void
    {
        $problems = self::referenceProblems($number, $reference);
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }
    }

    private static function accounts(): AccountResolver&EmergencyAccounts
    {
        $accounts = Federation::accounts();

        return $accounts instanceof EmergencyAccounts ? $accounts : throw new LogicException('Das Modul führt seine Notfallkonten nicht über den Core (EmergencyAccounts).');
    }
}
