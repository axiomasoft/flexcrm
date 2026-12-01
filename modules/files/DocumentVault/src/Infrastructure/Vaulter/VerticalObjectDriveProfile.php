<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\ConstructionObjectReference;
use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;

final class VerticalObjectDriveProfile extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile->key('vertical-object')->owners(ConstructionObjectReference::class)
            ->disk('vaulter_s3')->permissionDriver('azguard_enumerating')->grants()->shareLinks(false);
    }
}
