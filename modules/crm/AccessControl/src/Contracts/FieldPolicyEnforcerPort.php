<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Contracts;

interface FieldPolicyEnforcerPort
{
    public function assertWrite(ResolvedFieldPolicy $policy, array $input): void;

    public function assertQuery(ResolvedFieldPolicy $policy, array $query): void;

    public function projectRead(ResolvedFieldPolicy $policy, array $record): array;

    public function redactForAi(ResolvedFieldPolicy $policy, array $record): array;
}
