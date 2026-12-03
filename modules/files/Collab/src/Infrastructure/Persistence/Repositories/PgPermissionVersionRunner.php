<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Collab\Contracts\PermissionVersionBumper;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionRunner;
use Illuminate\Database\QueryException;

final readonly class PgPermissionVersionRunner implements PermissionVersionRunner
{
    public function __construct(
        private ScopedDatabasePort $transactions,
        private PermissionVersionBumper $versions,
    ) {}

    public function bump(string $companyId, PermissionScope $scope): PermissionChanged
    {
        return $this->transactions->run(function () use ($companyId, $scope): PermissionChanged {
            $db = $this->transactions->connection();
            $db->selectOne("SELECT pg_catalog.set_config('vaulter.tenant_id', ?, true)", [$companyId], false);
            try {
                return $this->versions->bump($db, $companyId, $scope, waitForFence: false);
            } catch (QueryException $failure) {
                if ((string) $failure->getCode() !== '55P03') {
                    throw $failure;
                }

                throw CollabProblems::fromCode(
                    'collaboration_fence_busy',
                    409,
                    retryable: true,
                    detail: 'Retry the collaboration permission bump.',
                );
            }
        });
    }
}
