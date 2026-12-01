<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class OrgCompanyReference extends Model
{
    protected $table = 'files.ref_org_companies';

    protected $connection = 'pgsql';

    protected $keyType = 'string';

    public $incrementing = false;
}
