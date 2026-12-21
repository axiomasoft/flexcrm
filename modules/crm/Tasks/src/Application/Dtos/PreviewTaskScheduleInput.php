<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class PreviewTaskScheduleInput
{
    /**
     * @param array{plannedStartAt?: string, planned_start_at?: string, estimatedSeconds?: int, estimated_seconds?: int}|null $change
     */
    public function __construct(
        public string $taskId,
        public ?array $change = null,
        public ?string $plannedStartAt = null,
        public ?int $estimatedSeconds = null,
        public string $zone = 'UTC',
    ) {}

    public function resolvedPlannedStartAt(): string
    {
        $val = $this->change['plannedStartAt']
            ?? $this->change['planned_start_at']
            ?? $this->plannedStartAt
            ?? '';

        return is_string($val) ? trim($val) : '';
    }

    public function resolvedEstimatedSeconds(): ?int
    {
        $val = $this->change['estimatedSeconds']
            ?? $this->change['estimated_seconds']
            ?? $this->estimatedSeconds;

        return is_int($val) ? $val : null;
    }
}
