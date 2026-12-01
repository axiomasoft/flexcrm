<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgAuditEncryptionIntents implements AuditEncryptionIntents
{
    public function __construct(private ConnectionInterface $db) {}

    public function prepare(ScopeContext $scope, string $operationId, string $subjectId): void
    {
        if (TransactionState::isOpen($this->db)) {
            throw new RuntimeException('Audit encryption must start outside a database transaction.');
        }
        TenantSqlTransaction::run($this->db, $scope, function () use ($scope, $operationId, $subjectId): void {
            if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6402))', [$operationId])) {
                throw new RuntimeException('Audit encryption is in progress.');
            }
            $this->db->affectingStatement(
                'INSERT INTO audit.sys_audit_encryption_intents VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
                [$operationId, $scope->scopeId, $subjectId],
            );

            if ($this->db->scalar('SELECT subject_id::text FROM audit.sys_audit_encryption_intents WHERE operation_id = ?', [$operationId])
                !== $subjectId) {
                throw new RuntimeException('Audit encryption operation was already used.');
            }
        });
    }
}
