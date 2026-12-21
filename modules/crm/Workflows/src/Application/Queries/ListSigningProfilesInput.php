<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

final readonly class ListSigningProfilesInput
{
    public function __construct(
        public ?string $legalEntityRef = null,
        public ?string $provider = null,
        public ?string $state = null,
        public ?string $cursor = null,
        public int $limit = 25,
    ) {
        if (($legalEntityRef !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $legalEntityRef) !== 1)
            || ($provider !== null && preg_match('/\A[a-z][a-z0-9_.-]{1,63}\z/', $provider) !== 1)
            || ($state !== null && !in_array($state, ['active', 'retired'], true))
            || $limit < 1 || $limit > 50) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid signing profiles filter.');
        }
    }
}
