<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class OrgUserReference extends Model
{
    protected $table = 'files.ref_org_users';

    protected $connection = 'pgsql';

    protected $keyType = 'string';

    public $incrementing = false;
}
