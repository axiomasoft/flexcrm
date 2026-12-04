<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;

/**
 * Time log entry recorded strictly in whole integer seconds (`DurationSeconds`).
 */
final readonly class TimeEntry
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $taskId,
        public string $userId,
        public DurationSeconds $durationSeconds,
        public string $loggedOn,
        public string $source = 'manual',
        public ?DateTimeImmutable $startedAt = null,
        public ?DateTimeImmutable $stoppedAt = null,
        public ?string $note = null,
        public ?DateTimeImmutable $createdAt = null,
    ) {}
}
