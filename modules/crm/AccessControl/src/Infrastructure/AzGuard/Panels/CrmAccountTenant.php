<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels;

use Illuminate\Database\Eloquent\Model;

/** Eloquent account tenant identity supplied to AzGuard after verification by the tenant initializer. */
final class CrmAccountTenant extends Model
{
    protected $table = 'public.tenant_binding';
    protected $connection = 'tenant';
    protected $keyType = 'string';
    public $incrementing = false;
}
