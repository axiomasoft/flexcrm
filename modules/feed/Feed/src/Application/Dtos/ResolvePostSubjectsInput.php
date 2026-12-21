<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dtos;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Contracts\FeedUuid;

final readonly class ResolvePostSubjectsInput
{
    public const array ALLOWED_TYPES = ['event', 'task', 'deal', 'file', 'document', 'canvas'];

    /** @param list<string> $postIds */
    public function __construct(public array $postIds)
    {
        if ($postIds === [] || count($postIds) > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_post_ids', 'post_ids must contain 1..100 UUIDs.');
        }
        foreach ($postIds as $id) {
            if (!is_string($id) || !FeedUuid::isValid($id)) {
                throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_post_ids', 'Invalid post_id UUID.');
            }
        }
    }
}
