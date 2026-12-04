<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Out-of-office approval delegation window (`workflows.ooo_delegations`).
 */
final class OooDelegation
{
    public function __construct(
        public readonly string $id,
        public readonly string $companyId,
        public readonly string $delegatorUserId,
        public readonly string $delegateUserId,
        public readonly DateTimeImmutable $startsAt,
        public readonly DateTimeImmutable $endsAt,
        public bool $isActive = true,
        public ?string $reason = null,
    ) {
        if ($delegatorUserId === $delegateUserId) {
            throw new InvalidArgumentException('OooDelegation delegatorUserId and delegateUserId must differ.');
        }
        if ($endsAt <= $startsAt) {
            throw new InvalidArgumentException('OooDelegation endsAt must be strictly after startsAt.');
        }
    }

    #[\NoDiscard]
    public function isActiveAt(DateTimeImmutable $at): bool
    {
        return $this->isActive && $at >= $this->startsAt && $at <= $this->endsAt;
    }
}
