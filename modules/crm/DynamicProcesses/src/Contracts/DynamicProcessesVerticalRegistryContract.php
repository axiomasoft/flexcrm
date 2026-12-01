<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Contracts;

interface DynamicProcessesVerticalRegistryContract
{
    /** @return array<string,string> Allowlisted variable paths and their types for the subject kind. */
    public function expressionVariables(string $kind): array;

    /** @return list<string> Registered transactional action intent types. */
    public function actions(string $kind): array;
}
