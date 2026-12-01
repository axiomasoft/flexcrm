<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureJobs;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final readonly class PgErasureJobs implements ErasureJobs
{
    private const array JSON = ['checkpoint', 'inventory_snapshot', 'held_artifacts', 'cell_receipts_json', 'spaces_checked'];

    public function __construct(private ConnectionInterface $db) {}

    public function submit(ScopeContext $scope, ErasureRequest $request): array
    {
        return TenantSqlTransaction::run($this->db, $scope, fn (): array => $this->persist($scope, $request));
    }

    public function persist(ScopeContext $scope, ErasureRequest $request): array
    {
        if ($this->db->transactionLevel() !== 1) {
            throw new \LogicException('Erasure intent requires a bound transaction.');
        }
        $this->db->insert(
            'INSERT INTO comms.msg_erasure_jobs (account_id, company_id, idempotency_key, subject_id, subject_type, erasure_mode)
            VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (company_id, idempotency_key) DO NOTHING',
            [$scope->accountId, $scope->scopeId, $request->key, $request->subjectId, $request->subjectType, $request->mode],
        );
        $row = $this->table()->where('idempotency_key', $request->key)->sole();
        if ($row->subject_id !== $request->subjectId || $row->subject_type !== $request->subjectType || $row->erasure_mode !== $request->mode) {
            throw new MessengerProblem(409, 'idempotency_key_conflict');
        }

        return $this->read($row->id);
    }

    public function job(ScopeContext $scope, string $id): array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, fn (): array => $this->read($id));
    }

    public function receipt(ScopeContext $scope, string $id): array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function () use ($id): array {
            $row = $this->db->table('comms.msg_erasure_receipts')->where('id', $id)
                ->select('id', 'erasure_job_id', 'subject_hash', 'outcome', 'signature_alg', 'created_at')
                ->selectRaw("canonical_payload_jcs::text AS payload, encode(signature, 'hex') AS signature")->first();
            if ($row === null) {
                throw new MessengerProblem(404, 'erasure_receipt_not_found');
            }
            $row->payload = json_decode($row->payload, flags: JSON_THROW_ON_ERROR);

            return (array) $row;
        });
    }

    public function claim(ScopeContext $scope, string $id, string $token): ?array
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($id, $token): ?array {
            $query = $this->table()->where('id', $id)->whereNotIn('status', ['completed', 'completed_with_legal_holds', 'failed'])
                ->whereRaw('(lease_until IS NULL OR lease_until < statement_timestamp())');
            $row = (clone $query)->lock('FOR UPDATE SKIP LOCKED')->first(['id']);
            if ($row === null) {
                return null;
            }
            $query->update(['lease_token' => $token, 'lease_until' => $this->db->raw("statement_timestamp() + interval '60 seconds'")]);

            return $this->read($id);
        });
    }

    public function checkpoint(ScopeContext $scope, string $id, string $token, array $changes): array
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($id, $token, $changes): array {
            $values = $changes;
            foreach (self::JSON as $name) {
                if (array_key_exists($name, $changes)) {
                    $values[$name] = $name === 'spaces_checked'
                        ? '{'.implode(',', $changes[$name]).'}'
                        : json_encode($changes[$name] === [] && $name !== 'held_artifacts' ? (object) [] : $changes[$name], JSON_THROW_ON_ERROR);
                }
            }
            $updated = $this->table()->where('id', $id)->where('lease_token', $token)
                ->whereRaw('lease_until > statement_timestamp()')->update($values + ['lease_token' => null, 'lease_until' => null]);
            if ($updated !== 1) {
                throw new MessengerProblem(409, 'erasure_lease_lost');
            }

            return $this->read($id);
        });
    }

    private function read(string $id): array
    {
        $row = $this->table()->where('id', $id)
            ->select('id', 'subject_id', 'subject_type', 'erasure_mode', 'status', 'phase',
                'checkpoint', 'inventory_snapshot', 'held_artifacts', 'cell_receipts_json')
            ->selectRaw('to_json(spaces_checked)::text AS spaces_checked')->first();
        if ($row === null) {
            throw new MessengerProblem(404, 'erasure_request_not_found');
        }
        $row->phase = (int) $row->phase;
        foreach (self::JSON as $name) {
            $row->{$name} = json_decode($row->{$name}, true, flags: JSON_THROW_ON_ERROR);
        }

        return (array) $row;
    }

    private function table(): Builder
    {
        return $this->db->table('comms.msg_erasure_jobs');
    }
}
