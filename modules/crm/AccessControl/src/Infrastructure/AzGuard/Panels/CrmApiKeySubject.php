<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels;

use Illuminate\Database\Eloquent\Model;

/** Eloquent API-key identity supplied to AzGuard after verification by the tenant initializer. */
final class CrmApiKeySubject extends Model
{
    protected $table = 'access.acc_user_role_assignments';
    protected $primaryKey = 'principal_id';
    protected $connection = 'tenant';
    protected $keyType = 'string';
    public $incrementing = false;

    public function getMorphClass(): string
    {
        return 'api_key';
    }
}
