<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Contracts\FeedUuid;

final readonly class EnsureProjectFeedGroupInput
{
    /** @param list<string> $initialMemberIds */
    public function __construct(
        public string $projectId,
        public string $name,
        public array $initialMemberIds,
        public int $aclEpoch,
    ) {
        if (!FeedUuid::isCanonicalLower($projectId) || preg_match('/\S/u', $name) !== 1 || strlen($name) > 512
            || str_contains($name, "\0") || $aclEpoch < 1 || !array_is_list($initialMemberIds)
            || array_any($initialMemberIds, static fn ($id): bool => !is_string($id) || !UuidV7::isValid($id))
            || count(array_unique($initialMemberIds)) !== count($initialMemberIds)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_project_group', 'Invalid project feed group parameters.');
        }
    }
}
