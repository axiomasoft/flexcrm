<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

interface TargetMetadataResolver
{
    /** Resolve an authorized logical target outside the write transaction. */
    public function resolve(string $type, string $targetId): ?TaskSummaryDto;
}
