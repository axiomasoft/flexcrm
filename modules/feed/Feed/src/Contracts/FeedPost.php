<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Contracts;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};

final readonly class FeedPost
{
    public function __construct(
        public string $id,
        public string $kind,
        public string $title,
        public ?string $body,
        public string $surface,
        public string $target,
        public ?string $departmentPath,
        public bool $requiresAck,
        public bool $applicableToNewHires = false,
        public ?DateTimeImmutable $ackDeadline = null,
        public ?DateTimeImmutable $pinnedUntil = null,
    ) {
        if ($requiresAck && $kind !== 'announcement') {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.requires_ack_invalid_kind', 'Only announcements can require acknowledgement.');
        }
        if (!FeedUuid::isValid($id) || !FeedUuid::isValid($target)
            || !in_array($kind, ['post', 'announcement', 'poll'], true)
            || !in_array($surface, ['company.feed', 'dept.feed', 'group.feed', 'holding.feed'], true)
            || ($surface === 'dept.feed') !== ($departmentPath !== null)
            || ($departmentPath !== null && preg_match('/\A[a-z0-9_]+(?:\.[a-z0-9_]+)*\z/', $departmentPath) !== 1)
            || trim($title) === '' || strlen($title) > 1024 || strlen($body ?? '') > 65536
            || (!$requiresAck && ($applicableToNewHires || $ackDeadline !== null))
            || ($requiresAck && $surface === 'holding.feed')) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_post', 'Invalid feed post definition.');
        }
    }

    public function company(FeedContext $context): ?string
    {
        return $this->surface === 'holding.feed' ? null : $context->companyId();
    }

    public function group(): ?string
    {
        return $this->surface === 'group.feed' ? $this->target : null;
    }
}
