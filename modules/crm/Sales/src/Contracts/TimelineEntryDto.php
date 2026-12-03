<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use DateTimeImmutable;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;

final readonly class TimelineEntryDto
{
    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @param non-empty-list<TimelineTarget> $targets
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $companyId,
        public DateTimeImmutable $occurredAt,
        public string $entryType,
        public TimelineVisibility $visibility,
        public string $sourceModule,
        public array $targets,
        public ?string $authorId = null,
        public ?string $sourceEventId = null,
        public ?string $sourceRefType = null,
        public ?string $sourceRefId = null,
        public ?string $title = null,
        public ?string $body = null,
        public array $payload = [],
    ) {
        if (count($targets) < 1 || count($targets) > 50
            || trim($entryType) === '' || trim($sourceModule) === ''
            || preg_match(self::UUID, $companyId) !== 1
            || ($authorId !== null && preg_match(self::UUID, $authorId) !== 1)
            || ($sourceEventId !== null && preg_match(self::UUID, $sourceEventId) !== 1)
            || ($sourceRefId !== null && preg_match(self::UUID, $sourceRefId) !== 1)
            || ($visibility === TimelineVisibility::PrivateAuthor && $authorId === null)
            || ($entryType === 'note' && ($sourceModule !== 'crm' || $sourceEventId !== null || $authorId === null || $body === null || trim($body) === ''))) {
            throw SalesProblems::invalidInput();
        }
    }
}
