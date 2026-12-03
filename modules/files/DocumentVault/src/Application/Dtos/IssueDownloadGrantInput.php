<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

final readonly class IssueDownloadGrantInput
{
    public function __construct(
        public string $node,
        public int|string $ttl = 60,
    ) {}
}
