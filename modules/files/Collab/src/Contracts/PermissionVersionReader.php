<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Contracts;

use Illuminate\Database\ConnectionInterface;

interface PermissionVersionReader
{
    /** @return array{drive:int,node:int,subject:int,global:int} */
    public function forNode(ConnectionInterface $db, string $company, string $drive, string $node, string $user): array;
}
