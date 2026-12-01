<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Revocation;

use Illuminate\Database\ConnectionInterface;

interface PermissionVersionsRepository
{
    public function bump(ConnectionInterface $db, string $company, PermissionScope $scope, bool $waitForFence = true): PermissionChanged;

    /** @param list<PermissionScope> $scopes */
    public function lockForWrite(ConnectionInterface $db, string $company, array $scopes): void;

    public function current(
        ConnectionInterface $db,
        string $company,
        PermissionScope $drive,
        PermissionScope $node,
        PermissionScope $subject,
    ): FourVector;

    /** @return list<PermissionChanged> */
    public function pending(ConnectionInterface $db, ?string $company = null): array;

    public function acknowledge(ConnectionInterface $db, PermissionChanged $change): void;
}
