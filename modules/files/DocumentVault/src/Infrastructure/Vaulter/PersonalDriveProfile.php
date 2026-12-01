<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgUserReference;
use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;

final class PersonalDriveProfile extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile->key('personal')->owners(OrgUserReference::class)
            ->disk('vaulter_s3')->permissionDriver('azguard_enumerating')->grants()->shareLinks(false);
    }
}
