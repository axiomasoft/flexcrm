<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Consumer;

use RuntimeException;

/**
 * Thrown when a worker or consumer lease fencing token is stale or expired.
 */
final class WorkerLeaseLostException extends RuntimeException {}
