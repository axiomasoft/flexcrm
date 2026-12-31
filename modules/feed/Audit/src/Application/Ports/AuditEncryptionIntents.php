<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexCMS\Kernel\Scope\ScopeContext;

interface AuditEncryptionIntents
{
    public function prepare(ScopeContext $scope, string $operationId, string $subjectId, string $inputHash): void;
}
