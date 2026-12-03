<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Activity;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;

final readonly class ActivityInput
{
    /** @param non-empty-list<TimelineTarget> $targets
     * @param array<string, mixed>|null $emailMeta
     * @param array<string, mixed>|null $callMeta
     */
    public function __construct(
        public string $type,
        public string $status,
        public string $direction,
        public string $subject,
        public array $targets,
        public ?string $description = null,
        public ?DateTimeImmutable $scheduledAt = null,
        public ?DateTimeImmutable $dueAt = null,
        public ?DateTimeImmutable $completedAt = null,
        public ?int $durationSeconds = null,
        public bool $private = false,
        public ?string $calendarEventId = null,
        public ?array $emailMeta = null,
        public ?array $callMeta = null,
    ) {
        if (!in_array($type, ['call', 'email', 'meeting'], true)
            || !in_array($status, ['planned', 'done', 'canceled', 'missed'], true)
            || !in_array($direction, ['in', 'out'], true) || trim($subject) === '' || $targets === []
            || ($durationSeconds !== null && $durationSeconds < 0)
            || (isset($emailMeta['message_id']) && (!is_string($emailMeta['message_id']) || trim($emailMeta['message_id']) === ''))) {
            throw SalesProblems::invalidInput();
        }
    }
}
