<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval;

use Illuminate\Database\ConnectionInterface;

interface ApproverDirectory
{
    /** @return list<string> */
    public function candidates(ConnectionInterface $db, string $company, string $initiator, ?string $dept, array $spec): array;

    public function department(ConnectionInterface $db, string $company, string $user, ?string $explicit = null, string $policy = 'reject'): ?string;

    public function isActive(ConnectionInterface $db, string $company, string $user): bool;

    public function roleExists(ConnectionInterface $db, string $company, string $role): bool;
}
