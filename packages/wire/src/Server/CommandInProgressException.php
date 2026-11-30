<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Server;

use FlexChassis\Wire\WireError;

final class CommandInProgressException extends WireError
{
    public function __construct()
    {
        parent::__construct('command_in_progress', 409, 'A command with this idempotency key is in progress.', true, 1);
    }
}
