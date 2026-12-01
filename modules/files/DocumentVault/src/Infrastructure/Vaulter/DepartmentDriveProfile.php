<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgDepartmentReference;
use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;

final class DepartmentDriveProfile extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile->key('department')->owners(OrgDepartmentReference::class)
            ->disk('vaulter_s3')->permissionDriver('azguard_enumerating')->grants()->shareLinks(false);
    }
}
