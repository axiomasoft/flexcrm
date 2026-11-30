<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels;

use Illuminate\Database\Eloquent\Model;

/** Eloquent user identity supplied to AzGuard after verification by the tenant initializer. */
final class CrmUserSubject extends Model
{
    protected $table = 'org.org_users';
    protected $connection = 'tenant';
    protected $keyType = 'string';
    public $incrementing = false;

    public function getMorphClass(): string
    {
        return 'user';
    }
}
