<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;

final class CompanyDriveProfile extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile->key('company')->owners(OrgCompanyReference::class)
            ->disk('vaulter_s3')->permissionDriver('azguard_enumerating')->grants()->shareLinks(false);
    }
}
