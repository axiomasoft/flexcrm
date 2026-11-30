<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Custody;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class BlobRetention
{
    public const PITR_HOURS = 168;
    public const MINIMUM_HOURS = self::PITR_HOURS + 48 + 1;

    public function __construct(public int $graceHours, public int $orphanGraceHours)
    {
        if (min($graceHours, $orphanGraceHours) < self::MINIMUM_HOURS) {
            throw new InvalidArgumentException('Vault GC and orphan grace must exceed the PITR window by 48 hours.');
        }
    }

    public function permitsDelete(DateTimeImmutable $now, DateTimeImmutable $deleteAfter, DateTimeImmutable $firstSeen): bool
    {
        $cutoff = $now->getTimestamp() - $this->graceHours * 3600;

        return $firstSeen->getTimestamp() <= $cutoff && $deleteAfter < $now;
    }
}
