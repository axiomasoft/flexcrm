<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

final readonly class RecentNodesInput
{
    public function __construct(public ?string $cursor = null, public int $limit = 50, public ?string $driveId = null) {}
}
