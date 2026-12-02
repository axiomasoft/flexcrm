<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\ErasureJobs;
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
            'INSERT INTO comms.msg_erasure_jobs (account_id, company_id, idempotency_key, subject_id, subject_type, erasure_mode, requested_by)
            VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (company_id, idempotency_key) DO NOTHING',
            [$scope->accountId, $scope->scopeId, $request->key, $request->subjectId, $request->subjectType, $request->mode, $scope->actorId],
        );
        $row = $this->table()->where('idempotency_key', $request->key)->sole();
        if ($row->subject_id !== $request->subjectId || $row->subject_type !== $request->subjectType || $row->erasure_mode !== $request->mode) {
            throw new DomainProblem(ProblemCategory::Conflict, 'audit.idempotency_key_conflict', 'Idempotency key conflict.');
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
            $row = $this->db->table('audit.sys_erasure_receipts')->where('erasure_job_id', $id)
                ->orWhere('id', $id)
                ->select('id', 'erasure_job_id', 'subject_hash', 'outcome', 'signature_alg', 'created_at')
                ->selectRaw("canonical_payload_jcs::text AS payload, encode(signature, 'hex') AS signature")->first();
            if ($row === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'audit.erasure_receipt_not_found', 'Erasure receipt not found.');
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

            return $this->read($id) + ['lease_token' => $token];
        });
    }

    public function checkpoint(ScopeContext $scope, string $id, string $token, array $changes): array
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($id, $token, $changes): array {
            $delay = max(0, min(300, (int) ($changes['retry_seconds'] ?? 0)));
            unset($changes['retry_seconds']);
            $values = $changes + ['next_attempt_at' => gmdate('Y-m-d H:i:s+00', time() + $delay)];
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
                throw new DomainProblem(ProblemCategory::Conflict, 'audit.erasure_lease_lost', 'Erasure lease was lost.');
            }

            return $this->read($id);
        });
    }

    public function completeKnowKit(ScopeContext $scope, string $id, string $operation): void
    {
        TenantSqlTransaction::run($this->db, $scope, function () use ($id, $operation): void {
            $job = $this->table()->where('id', $id)->lock('FOR UPDATE NOWAIT')->select('cell_receipts_json')->selectRaw('COALESCE(lease_until > statement_timestamp(), false) AS leased')->first();
            if ($job === null) {
                return;
            }
            $receipts = json_decode($job->cell_receipts_json, true, flags: JSON_THROW_ON_ERROR);
            $ai = $receipts['ai'] ?? null;
            if ($ai === null || ($ai['status'] === 'accepted' && $job->leased)) {
                throw new \RuntimeException('The local KnowKit operation is still being checkpointed.');
            }
            if ($ai['operation_id'] !== $operation) {
                throw new \RuntimeException('KnowKit completion does not match the recorded operation.');
            }
            if ($ai['status'] === 'accepted') {
                $receipts['ai']['status'] = 'completed';
                $this->table()->where('id', $id)->update([
                    'cell_receipts_json' => json_encode($receipts, JSON_THROW_ON_ERROR),
                    'next_attempt_at' => $this->db->raw('statement_timestamp()'),
                ]);
            }
        });
    }

    /** @return list<object{company_id: string, id: string, requested_by: ?string}> */
    public function due(ScopeContext $scope): array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, fn (): array => $this->table()
            ->whereIn('status', ['preflight', 'preflight_failed', 'running', 'awaiting_cell_completion'])
            ->whereRaw('next_attempt_at <= statement_timestamp()')
            ->whereRaw('(lease_until IS NULL OR lease_until <= statement_timestamp())')
            ->orderBy('next_attempt_at')->orderBy('id')->limit(20)->get(['company_id', 'id', 'requested_by'])->all());
    }

    private function read(string $id): array
    {
        $row = $this->table()->where('id', $id)
            ->select('id', 'subject_id', 'subject_type', 'erasure_mode', 'status', 'phase',
                'checkpoint', 'inventory_snapshot', 'held_artifacts', 'cell_receipts_json')
            ->selectRaw('to_json(spaces_checked)::text AS spaces_checked')
            ->first();
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'audit.erasure_request_not_found', 'Erasure request not found.');
        }
        $row->receipt_id = $this->db->table('audit.sys_erasure_receipts')
            ->where('erasure_job_id', $id)
            ->value('id');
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
