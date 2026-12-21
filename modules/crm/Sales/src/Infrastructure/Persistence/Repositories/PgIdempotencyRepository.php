<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;

final readonly class PgIdempotencyRepository implements IdempotencyRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function begin(string $companyId, string $scope, string $key, string $inputHash): ?array
    {
        $db = $this->database->connection();
        $table = $this->table();
        $db->delete(
            "DELETE FROM {$table} WHERE company_id = ? AND command_scope = ? AND idempotency_key = ? AND expires_at <= pg_catalog.clock_timestamp()",
            [$companyId, $scope, $key],
        );
        if ($this->tryClaim($db, $companyId, $scope, $key, $inputHash) !== null) {
            return null;
        }
        $existing = $db->selectOne(<<<SQL
            SELECT input_hash, http_status, response_payload
            FROM {$table}
            WHERE company_id = ? AND command_scope = ? AND idempotency_key = ?
            FOR UPDATE NOWAIT
            SQL, [$companyId, $scope, $key], false);
        if ($existing === null) {
            if ($this->tryClaim($db, $companyId, $scope, $key, $inputHash) !== null) {
                return null;
            }
            throw SalesProblems::fromCode('command_in_progress', 409, 'Operation in progress; retry.', true);
        }
        if ($existing->input_hash !== $inputHash) {
            throw SalesProblems::fromCode('idempotency_key_conflict', 409, 'Idempotency-Key was reused with a different request payload.');
        }

        return [
            'status' => (int) $existing->http_status,
            'payload' => json_decode((string) $existing->response_payload, true, flags: JSON_THROW_ON_ERROR),
        ];
    }

    public function complete(string $companyId, string $scope, string $key, int $status, array $payload): void
    {
        $table = $this->table();
        $this->database->connection()->update(<<<SQL
            UPDATE {$table}
            SET http_status = ?, response_payload = ?::jsonb
            WHERE company_id = ? AND command_scope = ? AND idempotency_key = ?
            SQL, [$status, json_encode($payload, JSON_THROW_ON_ERROR), $companyId, $scope, $key]);
    }

    private function tryClaim(object $db, string $companyId, string $scope, string $key, string $inputHash): ?string
    {
        $table = $this->table();
        $id = $db->scalar(<<<SQL
            INSERT INTO {$table}
                (company_id, command_scope, idempotency_key, input_hash, http_status, response_payload, expires_at)
            VALUES (?, ?, ?, ?, 102, '{}'::jsonb, pg_catalog.clock_timestamp() + interval '24 hours')
            ON CONFLICT (company_id, command_scope, idempotency_key) DO NOTHING
            RETURNING id
            SQL, [$companyId, $scope, $key, $inputHash], false);

        return is_string($id) ? $id : null;
    }

    private function table(): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.idempotency_keys' : 'crm.crm_idempotency_keys';
    }
}
