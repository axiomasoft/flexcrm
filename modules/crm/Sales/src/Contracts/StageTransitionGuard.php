<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

interface StageTransitionGuard
{
    /** @param array{key: string, hash: string}|null $command @return array<string, mixed> */
    public function move(
        SalesEntity $entity,
        string $id,
        string $stageId,
        int $version,
        ?string $status = null,
        ?string $reason = null,
        ?string $reasonId = null,
        ?array $command = null,
    ): array;
}
