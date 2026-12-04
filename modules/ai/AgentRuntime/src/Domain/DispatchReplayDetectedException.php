<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use RuntimeException;
use Throwable;

/**
 * Thrown on Step 4 (`authorize_dispatch` returned `$authResult->replayed === true`) or Step 5
 * (local PG CAS conflict in `ai.ai_llm_dispatch_guards`) to block duplicate `AgentHub` dispatches (`S01`/`S05`).
 */
final class DispatchReplayDetectedException extends RuntimeException
{
    public readonly string $errorCode;

    public readonly int $httpStatus;

    public function __construct(
        public readonly string $dispatchId,
        public readonly string $reservationId,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $this->errorCode = 'ai.dispatch_replay_detected';
        $this->httpStatus = 409;

        parent::__construct(
            $message ?? sprintf(
                'Replay detected for metered LLM dispatch "%s" (reservation "%s"); AgentHub socket execution aborted.',
                $dispatchId,
                $reservationId,
            ),
            $this->httpStatus,
            $previous,
        );
    }
}
