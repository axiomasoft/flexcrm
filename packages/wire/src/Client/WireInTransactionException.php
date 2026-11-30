<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Client;

use FlexChassis\Wire\WireError;

final class WireInTransactionException extends WireError
{
    public function __construct()
    {
        parent::__construct('wire.in_transaction', 500, 'Wire calls require all database connections to be outside transactions.');
    }
}
