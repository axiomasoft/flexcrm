<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dtos;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;

final readonly class ResolveDiscussionInput
{
    /** @param array{type: string, id: string} $subject */
    public function __construct(public array $subject)
    {
        if (!isset($subject['type'], $subject['id']) || !is_string($subject['type'])
            || !EntityReference::isUuid($subject['id'])) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_entity_ref', 'Invalid discussion subject.');
        }
    }

    public function entity(): EntityReference
    {
        return new EntityReference($this->subject['type'], $this->subject['id']);
    }
}
