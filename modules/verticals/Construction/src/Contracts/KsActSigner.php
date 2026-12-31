<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Contracts;

use FlexCMS\Wire\Signing\WireContext;

interface KsActSigner
{
    /** Dispatch a persisted pending snapshot using the original operation ID on every retry. */
    public function render(WireContext $context, string $operationId, string $actId, array $snapshot, array $target): string;
}
