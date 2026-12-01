<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use Illuminate\Database\Connection;

interface RenderLegalHoldRecorder
{
    /** Places the hold in the same transaction that inserted the revision. */
    public function place(Connection $db, ScopeContext $scope, RenderClaim $claim, string $revision): ?string;
}
