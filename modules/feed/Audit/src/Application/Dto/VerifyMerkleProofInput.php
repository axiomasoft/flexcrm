<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class VerifyMerkleProofInput
{
    public function __construct(
        public string $eventId,
    ) {}
}
