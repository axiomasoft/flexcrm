<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Feed\Domain\Contracts\FeedSubjectErasure;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgErasureInventory
{
    /** @var list<string> */
    private const array AUDIT_RELATIONS = [
        'audit.sys_audit_log',
        'audit.sys_erasure_certificates',
        'audit.sys_erasure_receipts',
    ];

    public function __construct(
        private ConnectionInterface $db,
        private ?FeedSubjectErasure $feedErasure = null,
    ) {}

    /** @return list<string> */
    public function verify(ScopeContext $scope): array
    {
        TenantSqlTransaction::readOnly($this->db, $scope, function (): void {
            foreach (self::AUDIT_RELATIONS as $relation) {
                if ($this->db->scalar("SELECT COALESCE(has_table_privilege(to_regclass(?), 'SELECT'), false)",
                    [$relation], false) !== true) {
                    throw new RuntimeException('An Audit erasure relation is unavailable.');
                }
            }
        });
        $this->feedErasure?->verifyInventory($scope);

        return SubjectErasureOrchestrator::REQUIRED_SPACES;
    }
}
