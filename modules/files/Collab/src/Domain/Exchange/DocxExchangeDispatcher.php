<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Domain\Exchange;

use FlexChassis\Kernel\Scope\ScopeContext;

interface DocxExchangeDispatcher
{
    public function queue(ScopeContext $scope, object $actor, string $nodeId, string $idempotencyKey, ?string $docxBytes): DocxJob;

    public function status(ScopeContext $scope, object $actor, string $nodeId, string $jobId): DocxJob;
}
