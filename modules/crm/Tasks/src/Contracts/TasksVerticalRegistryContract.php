<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

interface TasksVerticalRegistryContract
{
    /** Register a vertical-owned ext.<vertical_key>.<slug> type in the current company. */
    public function registerTaskType(string $verticalKey, string $slug, ?string $parentTypeId = null): string;
}
