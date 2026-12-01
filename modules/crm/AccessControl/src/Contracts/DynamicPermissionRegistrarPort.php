<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Contracts;

use Illuminate\Database\ConnectionInterface;

interface DynamicPermissionRegistrarPort
{
    /** @param non-empty-list<string> $keys */
    public function register(ConnectionInterface $db, string $accountId, array $keys): void;
}
