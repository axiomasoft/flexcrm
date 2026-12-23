<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeMergeAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OfficeMergeController
{
    public function __construct(
        private readonly OfficeMergeAdapter $adapter,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        return $this->adapter->dispatch($request, 'preview');
    }

    public function commit(Request $request, string $planId): JsonResponse
    {
        return $this->adapter->dispatch($request, 'commit', $planId);
    }

    public function status(Request $request, string $planId): JsonResponse
    {
        return $this->adapter->dispatch($request, 'status', $planId);
    }
}
