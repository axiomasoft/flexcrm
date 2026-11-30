<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Client;

use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireResult;

final readonly class WireReceipt
{
    public bool $replayed;

    public function __construct(
        public string $operationId,
        public JcsDigest $inputHash,
        public WireResult $result,
    ) {
        $this->replayed = $result->replayed;
    }
}
