<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Domain\AuditPartition;

interface AuditArchiveCopy
{
    /** @return resource A private temporary compressed artifact, positioned at the start. */
    public function copy(ScopeContext $scope, AuditPartition $partition, string $rowCount);
}
