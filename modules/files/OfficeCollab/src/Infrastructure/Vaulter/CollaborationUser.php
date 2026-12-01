<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use Illuminate\Foundation\Auth\User;

final class CollaborationUser extends User
{
    protected $keyType = 'string';

    public $incrementing = false;

    public function getMorphClass(): string
    {
        return 'org_user';
    }
}
