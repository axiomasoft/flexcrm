<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

final readonly class SaveSigningProfileInput
{
    public function __construct(
        public string $legalEntityRef,
        public string $provider,
        public string $simulatorScenario,
        public string $validFrom,
        public int $expectedVersion,
    ) {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $legalEntityRef) !== 1) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid legalEntityRef.');
        }
        // Only simulator profiles are permitted in F9.1; live providers are rejected fail-closed.
        if ($provider !== 'simulator') {
            throw WorkflowsProblems::fromCode('live_provider_disabled', 422, 'Only the simulator provider is enabled.');
        }
        if (preg_match('/\A[a-zA-Z0-9._-]{1,118}\z/', $simulatorScenario) !== 1
            || $expectedVersion < 0
            || strtotime($validFrom) === false) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid signing profile input.');
        }
    }
}
