<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexCrm\Modules\Organization\Contracts\AccessProofContract;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;

interface OrgMutationPolicy
{
    public function assertEpochs(OrgActorContext $actor, AccessProofContract $proof): void;
}
