<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;

interface OrgMutationPolicy
{
    public function assertEpochs(OrgActorContext $actor, AccessProof $proof): void;
}
