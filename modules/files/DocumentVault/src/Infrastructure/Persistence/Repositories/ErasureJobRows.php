<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/** All reads and writes stay on the transaction's primary connection. */
final readonly class ErasureJobRows
{
    private const FIELDS = [
        'id', 'account_id', 'orchestrator_run_id', 'subject_person_id', 'legal_basis', 'statutory_deadline_at',
        'state', 'pitr_safe_after', 'jcs_digest', 'idempotency_expires_at', 'rkn179_log_extract',
        'rkn179_act_node_id', 'created_at', 'completed_at',
    ];

    public function __construct(private Connection $tx, private string $account) {}

    public function jobs(): Builder
    {
        return $this->tx->table('files.erasure_jobs')->useWritePdo()->where('account_id', $this->account)
            ->select(self::FIELDS);
    }

    public function items(): Builder
    {
        return $this->tx->table('files.erasure_job_items')->useWritePdo()->where('account_id', $this->account);
    }

    public function activeFor(string $subject): bool
    {
        return $this->jobs()->where('subject_person_id', $subject)
            ->whereIn('state', ['awaiting_pitr_horizon', 's3_purging'])->exists();
    }

    public function withItems(?object $job): ?array
    {
        if ($job === null) {
            return null;
        }
        $items = $this->items()->where('erasure_job_id', $job->id)->orderBy('id')
            ->get(['id', 'target_type', 'target_id', 'state', 'blocking_hold_ids', 'dek_shred_lsn', 'purged_at'])
            ->map(static fn (object $item): array => (array) $item)->all();

        return (array) $job + ['items' => $items];
    }

    public function create(array $data, array $items, bool $completeEmpty = false): object
    {
        $id = $data['id'] ?? (string) Str::uuid7();
        $fields = implode(', ', self::FIELDS);
        $job = $this->tx->selectOne(<<<SQL
            INSERT INTO files.erasure_jobs (
                id, account_id, orchestrator_run_id, subject_person_id, legal_basis, statutory_deadline_at,
                state, pitr_safe_after, jcs_digest, idempotency_expires_at, completed_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CASE WHEN ?::boolean THEN clock_timestamp() END)
            RETURNING $fields
            SQL, [
                $id, $this->account, $data['orchestrator_run_id'], $data['subject_person_id'] ?? null,
                $data['legal_basis'], $data['statutory_deadline_at'], $data['state'] ?? 'awaiting_pitr_horizon',
                $data['pitr_safe_after'] ?? null, $data['jcs_digest'] ?? null, $data['idempotency_expires_at'] ?? null,
                $completeEmpty && $items === [],
            ], false);

        if ($items !== []) {
            $targets = array_map(static fn (array $item): array => [
                'id' => (string) Str::uuid7(), 'kind' => $item['target_type'], 'target' => $item['target_id'],
            ], array_values($items));
            $this->tx->insert(<<<'SQL'
                INSERT INTO files.erasure_job_items (id, account_id, erasure_job_id, target_type, target_id, state)
                SELECT id, ?, ?, kind, target, 'pending_eval'
                FROM jsonb_to_recordset(?::jsonb) AS items(id uuid, kind text, target uuid)
                ON CONFLICT (erasure_job_id, target_type, target_id) DO NOTHING
                SQL, [$this->account, $id, json_encode($targets, JSON_THROW_ON_ERROR)]);
        }

        return $job;
    }
}
