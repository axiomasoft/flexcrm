<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ConstructionObjectReference extends Model
{
    protected $table = 'files.crm_entity_acl_entries';

    protected $primaryKey = 'entity_id';

    protected $connection = 'pgsql';

    protected $keyType = 'string';

    public $incrementing = false;

    protected static function booted(): void
    {
        static::addGlobalScope('entity_type', static fn (Builder $query) => $query->where('entity_type', 'cns_object'));
    }
}
