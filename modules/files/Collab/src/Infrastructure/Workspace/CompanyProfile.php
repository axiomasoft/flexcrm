<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Workspace;

use Vaulter\Drive\Profiles\Profile;
use Vaulter\Drive\Profiles\ProfileProvider;

final class CompanyProfile extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile->key('company')->permissionDriver('workspace');
    }
}
