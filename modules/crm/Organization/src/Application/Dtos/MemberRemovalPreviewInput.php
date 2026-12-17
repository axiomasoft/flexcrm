<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Dtos;

final readonly class MemberRemovalPreviewInput
{
    public function __construct(public string $userId, public int $expectedVersion) {}
}
