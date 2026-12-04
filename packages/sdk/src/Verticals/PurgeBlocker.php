<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Verticals;

use DateTimeImmutable;
use FlexCrm\Sdk\Entity\EntityRef;
use InvalidArgumentException;

final readonly class PurgeBlocker
{
    public function __construct(
        public string $blockerCode,
        public string $reason,
        public ?DateTimeImmutable $retainUntil = null,
        public ?EntityRef $blockingEntityRef = null,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_.-]{2,63}\z/', $this->blockerCode) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid PurgeBlocker blockerCode "%s".', $this->blockerCode));
        }

        if (trim($this->reason) === '') {
            throw new InvalidArgumentException('PurgeBlocker reason must not be empty.');
        }
    }
}
