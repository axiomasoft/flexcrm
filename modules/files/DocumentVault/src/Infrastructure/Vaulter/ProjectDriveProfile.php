<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The signed Projects binding is the owner projection. No second Vaulter profile,
 * no cross-cell project table and no CRM deal ACL rows for this owner.
 */
final class ProjectDriveProfile extends Model
{
    public const string OWNER = 'projects.project';
    public const string PROFILE = 'crm-entity';

    protected $connection = 'pgsql';
    protected $table = 'files.v_drives';
    protected $primaryKey = 'owner_id';
    protected $keyType = 'string';
    public $incrementing = false;

    protected static function booted(): void
    {
        static::addGlobalScope('project', static fn (Builder $query) => $query
            ->where('owner_type', self::OWNER)->where('profile', self::PROFILE)->where('status', 'active'));
    }
}
