<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\DescribesRights;
use Illuminate\Contracts\Auth\Authenticatable;

final class OverviewTexts implements DescribesRights
{
    public function describeRole(string $role): ?array
    {
        return match ($role) {
            'member' => ['name' => 'Mitglied', 'description' => null],
            'reader' => ['name' => 'Lesen', 'description' => 'Liest Begriffe'],
            'editor' => ['name' => 'Redaktion', 'description' => null],
            'lead' => ['name' => 'Fachleitung', 'description' => 'Betreut ein Fach'],
            'moderation' => ['name' => 'Moderation', 'description' => 'Moderiert'],
            'user_admin', 'platform_admin' => ['name' => 'Betrieb', 'description' => null],
            default => null,
        };
    }

    public function describeAbility(string $ability): ?string
    {
        return null;
    }

    public function basicRights(Authenticatable $account): array
    {
        return ['Eigene Beiträge schreiben'];
    }

    public function organizationName(string $organizationId): ?string
    {
        return ['0193a1b2-0000-7000-8000-00000000a001' => 'Eigene Schule', '0193a1b2-0000-7000-8000-00000000a002' => 'Schule Beispiel'][$organizationId] ?? null;
    }

    public function assigningContact(string $organizationId): ?array
    {
        return RightsOverviewTest::$contact;
    }
}
