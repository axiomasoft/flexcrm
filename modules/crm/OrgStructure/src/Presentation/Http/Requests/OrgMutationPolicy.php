<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;

interface OrgMutationPolicy
{
    public function assertEpochs(OrgActorContext $actor, AccessProofContract $proof): void;
}
