<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class RecordNodeViewInput
{
    public function __construct(
        #[FromRoute] public string $node,
        public ?string $revisionId = null,
        public bool $markSeen = false,
    ) {}
}
