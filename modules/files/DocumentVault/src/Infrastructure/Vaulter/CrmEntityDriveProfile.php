<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\CrmDealReference;
use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;

final class CrmEntityDriveProfile extends ProfileProvider
{
    public function __construct(private readonly string $driver = 'azguard_enumerating') {}

    public function profile(Profile $profile): Profile
    {
        return $profile->key(ProjectDriveProfile::PROFILE)->owners(CrmDealReference::class, ProjectDriveProfile::class)
            ->disk('vaulter_s3')->permissionDriver($this->driver)->grants()->shareLinks(false);
    }
}
