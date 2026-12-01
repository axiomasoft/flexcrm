<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;

final readonly class ConfirmationChannel
{
    /** @param list<string> $allowed */
    public function __construct(public string $value, array $allowed)
    {
        if (!preg_match('/\A[a-z][a-z0-9._:-]{0,63}\z/', $value)
            || in_array($value, ['model', 'transcript', 'assistant', 'system', 'unknown'], true)
            || !in_array($value, $allowed, true)) {
            throw new RuntimeFailure(400, 'invalid_confirmation_channel');
        }
    }
}
