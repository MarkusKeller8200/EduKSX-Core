<?php

namespace EduKSX\Core\Accounts;

/**
 * Angaben für ein neues Konto aus einer angenommenen Anfrage (#354). Nur für {@see AccountProvisioning::create()};
 * nicht speichern ausser im Konto selbst.
 *
 * @experimental
 */
final class NewAccount
{
    /** @param  list<string>  $scopes */
    public function __construct(
        public readonly string $kind,
        #[\SensitiveParameter] public readonly string $email,
        #[\SensitiveParameter] public readonly ?string $displayName,
        public readonly string $role,
        public readonly array $scopes,
        public readonly ?string $organizationId,
        public readonly string $privacyNoticeVersion,
        public readonly ?string $invitedById,
        public readonly ?string $approvedById,
    ) {}
}
