<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgAuditEncryptionIntents implements AuditEncryptionIntents
{
    public function __construct(private ConnectionInterface $db) {}

    public function prepare(ScopeContext $scope, string $operationId, string $subjectId, string $inputHash): void
    {
        if (TransactionState::isOpen($this->db)) {
            throw new RuntimeException('Audit encryption must start outside a database transaction.');
        }
        TenantSqlTransaction::run($this->db, $scope, function () use ($scope, $operationId, $subjectId, $inputHash): void {
            if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6402))', [$operationId])) {
                throw new WireError('audit_append_in_progress', 409, 'Audit encryption is in progress.', true);
            }
            $this->db->affectingStatement(
                'INSERT INTO audit.sys_audit_encryption_intents VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                [$operationId, $scope->scopeId, $subjectId, $inputHash],
            );

            $intent = $this->db->selectOne('SELECT subject_id::text, input_hash FROM audit.sys_audit_encryption_intents WHERE operation_id = ?',
                [$operationId], false);
            if ($intent === null || $intent->subject_id !== $subjectId || !hash_equals($intent->input_hash, $inputHash)) {
                throw new WireError('audit_operation_conflict', 409, 'Audit encryption operation was already used.');
            }
        });
    }
}
