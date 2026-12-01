<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Actions;

use FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimePrincipal;
use InvalidArgumentException;

final readonly class FenceAgentContextAction
{
    public function __construct(private RunStateStore $runs) {}

    /** The host calls this before acknowledging the authenticated role or policy change. */
    public function execute(RuntimePrincipal $scope, string $eventId, int $watermark, ?string $previousRole = null): void
    {
        if (!preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $eventId) || $watermark < 1) {
            throw new InvalidArgumentException('The change requires a verified event identity and watermark.');
        }
        $this->runs->fence($scope, $eventId, $watermark, $previousRole);
    }
}
