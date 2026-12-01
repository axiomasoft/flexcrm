<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Contracts;

interface VerticalExportPort
{
    /** Create a durable, scoped export request and return its identifier. */
    public function requestExport(string $accountId, string $companyId, string $actorId): string;
}
