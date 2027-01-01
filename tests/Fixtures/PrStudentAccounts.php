<?php

namespace EduKSX\Core\Tests\Fixtures;

use EduKSX\Core\Accounts\StudentPasskeyAccounts;
use Illuminate\Contracts\Auth\Authenticatable;

/** Wie {@see PrAccounts}, mit Klassen: Lernende und Lehrpersonen stehen in `$classes` (#424, §3e). */
final class PrStudentAccounts extends PrAccounts implements StudentPasskeyAccounts
{
    /** @var array<string, list<string>> Konto-ID → Klassen */
    public static array $classes = [];

    public static ?string $contact = 'schulleitung@schule.example';

    public function hasGroup(?string $organizationId, string $groupId): bool
    {
        return $organizationId !== null && in_array($groupId, array_merge(...array_values(self::$classes)), true);
    }

    public function studentGroups(string $accountId): array
    {
        return self::$classes[strtolower($accountId)] ?? [];
    }

    public function taughtGroups(Authenticatable $teacher): array
    {
        return self::$classes[(string) $teacher->getAuthIdentifier()] ?? [];
    }

    public function groupStudents(string $groupId): iterable
    {
        foreach ($this->passkeyAccounts() as $account) {
            if ($account->onlyStudent() && in_array($groupId, $this->studentGroups($account->id), true)) {
                yield $account;
            }
        }
    }

    public function forgetPassword(string $accountId): void
    {
        $this->user($accountId)->forceFill(['password' => ''])->save();
    }

    public function verifyPassword(string $accountId, string $password): bool
    {
        return $this->user($accountId)->password !== '' && parent::verifyPassword($accountId, $password);
    }

    public function studentPasskeyContact(?string $organizationId): ?string
    {
        return self::$contact;
    }
}
