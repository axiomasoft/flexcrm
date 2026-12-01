<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Erasure\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureRequest;

interface ErasureJobs
{
    public function submit(ScopeContext $scope, ErasureRequest $request): array;

    public function job(ScopeContext $scope, string $id): array;

    public function receipt(ScopeContext $scope, string $id): array;

    public function claim(ScopeContext $scope, string $id, string $token): ?array;

    public function checkpoint(ScopeContext $scope, string $id, string $token, array $changes): array;
}
