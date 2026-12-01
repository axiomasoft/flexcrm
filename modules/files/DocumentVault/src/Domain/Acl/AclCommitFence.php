<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Acl;

use Illuminate\Database\Connection;

interface AclCommitFence
{
    public function publish(string $company, string $user): void;

    public function canRead(Connection $standby, string $company, string $user): bool;
}
