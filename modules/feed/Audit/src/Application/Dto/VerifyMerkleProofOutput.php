<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class VerifyMerkleProofOutput
{
    /**
     * @param list<string> $inclusionPath
     */
    public function __construct(
        public string $eventId,
        public bool $verified,
        public string $partitionName,
        public string $merkleRoot,
        public array $inclusionPath = [],
    ) {}
}
