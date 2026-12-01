<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Wire;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\McpHub\Contracts\McpDeadline;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;

final class McpDeadlineAdmission
{
    public static function admit(?string $remaining, int $startedAtNs): McpDeadline
    {
        if ($remaining === null || preg_match('/\A[1-9][0-9]{0,5}\z/', $remaining) !== 1
            || (int) $remaining > WireDeadlineBudget::MAX_MS) {
            throw new McpFailure('invalid_deadline');
        }
        $deadline = new McpDeadline((int) $remaining, $startedAtNs);
        if ($deadline->remainingMs() < WireDeadlineBudget::RECEIVER_MIN_MS) {
            throw new McpFailure('deadline_exceeded', 504, -32000);
        }

        return $deadline;
    }
}
