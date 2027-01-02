<?php

namespace EduKSX\Core\Tests\Fixtures\Admin;

use Illuminate\Foundation\Auth\User;

/** Erfundenes Konto für die Tests der Administrationsseiten (#679 bis #681). */
final class PageUser extends User
{
    public const ORG_A = '0193a1b2-0000-7000-8000-0000000000aa';

    public const ORG_B = '0193a1b2-0000-7000-8000-0000000000bb';

    protected $table = 'page_users';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
