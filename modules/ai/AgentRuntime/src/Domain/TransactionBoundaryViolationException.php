<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use RuntimeException;
use Throwable;

/**
 * Thrown on Step 1 of `AgentHubMeteredModelTransport` (and before any remote Wire/socket I/O)
 * when an active PostgreSQL transaction (`transactionLevel() !== 0`) is detected (`S04`).
 */
final class TransactionBoundaryViolationException extends RuntimeException
{
    public readonly string $errorCode;

    public readonly int $httpStatus;

    public function __construct(
        public readonly string $connectionName = 'tenant',
        public readonly int $transactionLevel = 1,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $this->errorCode = 'ai.tx0_boundary_violation';
        $this->httpStatus = 500;

        parent::__construct(
            $message ?? sprintf(
                'S04 Violation: metered model dispatch and external Wire I/O require Tx0 (connection "%s" has transactionLevel=%d).',
                $connectionName,
                $transactionLevel,
            ),
            $this->httpStatus,
            $previous,
        );
    }
}
