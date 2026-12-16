<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class KeyErasure
{
    /**
     * @param list<array{target_type: string, target_id: string, company_id?: string}> $shredTargets
     * @param list<array{target_type: string, target_id: string, blocking_hold_ids: list<string>, company_id?: string}> $blockedItems
     * @return array<string, mixed>
     */
    public static function apply(
        Connection $tx,
        string $accountId,
        string $erasureJobId,
        array $shredTargets,
        array $blockedItems,
        ?DateTimeImmutable $pitrSafeAfter,
    ): array {
        $lsn = null;

        if ($shredTargets !== []) {
            $lsnRow = $tx->selectOne('SELECT pg_catalog.pg_current_wal_lsn()::text AS lsn', [], false);
            $lsn = (string) ($lsnRow?->lsn ?? '0/0');

            /** @var array<string, array{blobs: list<string>, nodes: list<string>}> $byCompany */
            $byCompany = [];
            foreach ($shredTargets as $target) {
                $tid = $target['target_id'];
                $cid = $target['company_id'] ?? self::resolveTargetCompanyInTx($tx, $accountId, $target['target_type'], $tid);
                $byCompany[$cid] ??= ['blobs' => [], 'nodes' => []];
                if ($target['target_type'] === 'blob_pointer') {
                    $byCompany[$cid]['blobs'][] = $tid;
                } else {
                    $byCompany[$cid]['nodes'][] = $tid;
                }
            }

            foreach ($byCompany as $companyId => $group) {
                ComplianceTransaction::bind($tx, $accountId, $companyId);
                self::pointers($tx, $accountId, $companyId, $group['blobs'], $group['nodes'])->update([
                    'dek_wrapped' => null,
                    'dek_shred_lsn' => $lsn,
                    'subject_person_ids' => '{}',
                    'search_hidden' => true,
                ]);
            }

            $tx->update(<<<'SQL'
                UPDATE files.erasure_job_items i
                SET state = 'dek_shredded', dek_shred_lsn = ?::pg_lsn
                FROM jsonb_to_recordset(?::jsonb) AS target(target_type text, target_id uuid)
                WHERE i.account_id = ? AND i.erasure_job_id = ?
                  AND i.target_type = target.target_type AND i.target_id = target.target_id
                SQL, [$lsn, json_encode(array_values($shredTargets), JSON_THROW_ON_ERROR), $accountId, $erasureJobId]);
        }

        foreach ($blockedItems as $blocked) {
            $tid = $blocked['target_id'];
            $cid = $blocked['company_id'] ?? self::resolveTargetCompanyInTx($tx, $accountId, $blocked['target_type'], $tid);
            ComplianceTransaction::bind($tx, $accountId, $cid);
            $holdArray = '{'.implode(',', $blocked['blocking_hold_ids']).'}';

            $pointer = $blocked['target_type'] === 'blob_pointer';
            self::pointers($tx, $accountId, $cid, $pointer ? [$tid] : [], $pointer ? [] : [$tid])
                ->update(['search_hidden' => true]);

            $tx->update(
                <<<'SQL'
                UPDATE files.erasure_job_items
                SET state = 'blocked_by_legal_hold',
                    blocking_hold_ids = ?::uuid[]
                WHERE account_id = ?::uuid
                  AND erasure_job_id = ?::uuid
                  AND target_type = ?
                  AND target_id = ?::uuid
                SQL,
                [$holdArray, $accountId, $erasureJobId, $blocked['target_type'], $tid],
            );
        }

        $jobState = match (true) {
            $shredTargets === [] && $blockedItems === [] => 'nothing_matched',
            $shredTargets === [] && $blockedItems !== [] => 'blocked_by_legal_hold',
            default => 'awaiting_pitr_horizon',
        };

        $updatedJob = $tx->selectOne(
            <<<'SQL'
            UPDATE files.erasure_jobs
            SET state = ?,
                pitr_safe_after = ?::timestamptz,
                completed_at = CASE WHEN ? = 'nothing_matched' THEN clock_timestamp() ELSE completed_at END
            WHERE account_id = ?::uuid AND id = ?::uuid
            RETURNING id, account_id, orchestrator_run_id, subject_person_id,
                      legal_basis, statutory_deadline_at, state, pitr_safe_after,
                      jcs_digest, idempotency_expires_at,
                      rkn179_log_extract, rkn179_act_node_id, created_at, completed_at
            SQL,
            [
                $jobState,
                $shredTargets !== [] ? $pitrSafeAfter?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP') : null,
                $jobState,
                $accountId,
                $erasureJobId,
            ],
            false,
        );

        $result = (array) $updatedJob;
        $result['dek_shred_lsn'] = $lsn;

        return $result;
    }

    private static function resolveTargetCompanyInTx(Connection $tx, string $accountId, string $targetType, string $targetId): string
    {
        if ($targetType === 'node') {
            $row = $tx->selectOne(
                'SELECT company_id::text AS company_id FROM files.resolve_node_companies_v1(?::uuid, ?::uuid[]) LIMIT 1',
                [$accountId, '{'.$targetId.'}'],
                false,
            );
            if ($row !== null && isset($row->company_id)) {
                return (string) $row->company_id;
            }
        }

        $existingCompany = $tx->selectOne("SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') AS cid", [], false);

        return is_string($existingCompany?->cid) && $existingCompany->cid !== '' ? $existingCompany->cid : $accountId;
    }

    /**
     * @param list<string> $blobs
     * @param list<string> $nodes
     */
    private static function pointers(Connection $tx, string $account, string $company, array $blobs, array $nodes): Builder
    {
        $nodeIds = '{'.implode(',', $nodes).'}';

        return $tx->table('files.blob_pointers')->where(['account_id' => $account, 'company_id' => $company])
            ->where(static fn (Builder $q) => $q->whereRaw('id = ANY(?::uuid[])', ['{'.implode(',', $blobs).'}'])
                ->orWhereRaw('node_id = ANY(?::uuid[])', [$nodeIds])
                ->orWhere(static fn (Builder $owner) => $owner
                    ->where('owner_entity_type', 'files.node')->whereRaw('owner_entity_id = ANY(?::uuid[])', [$nodeIds])));
    }
}
