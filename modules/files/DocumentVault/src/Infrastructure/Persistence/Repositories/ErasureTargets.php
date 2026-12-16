<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use Closure;
use Illuminate\Database\Connection;
use LogicException;

final readonly class ErasureTargets
{
    /** Return a deduplicated target list and lock corresponding pointers and nodes in stable order. */
    public static function collect(
        Connection $tx,
        string $accountId,
        string $defaultCompanyId,
        ?string $normalizedSubjectId,
        array $explicitNodeIds,
        Closure $enumerateSubjectTargets,
    ): array {
        $targets = [];
        $seenKeys = [];
        if ($normalizedSubjectId !== null) {
            foreach ($enumerateSubjectTargets($accountId, $normalizedSubjectId) as $row) {
                $tid = strtolower((string) $row['target_id']);
                $type = (string) ($row['target_type'] ?? 'blob_pointer');
                $key = $type.':'.$tid;
                if (! isset($seenKeys[$key])) {
                    $seenKeys[$key] = true;
                    $targets[] = [
                        'target_type' => $type,
                        'target_id' => $tid,
                        'company_id' => strtolower((string) ($row['company_id'] ?? $defaultCompanyId)),
                        'node_id' => isset($row['node_id']) && $row['node_id'] !== null ? strtolower((string) $row['node_id']) : null,
                    ];
                }
            }
        }

        if ($explicitNodeIds !== []) {
            $normalizedExplicit = array_values(array_unique(array_map(strtolower(...), $explicitNodeIds)));
            $nodeCompanyRows = $tx->select(
                'SELECT node_id::text AS node_id, company_id::text AS company_id FROM files.resolve_node_companies_v1(?::uuid, ?::uuid[])',
                [$accountId, '{'.implode(',', $normalizedExplicit).'}'],
                false,
            );
            $nodeCompanyMap = [];
            foreach ($nodeCompanyRows as $row) {
                $nodeCompanyMap[strtolower((string) $row->node_id)] = strtolower((string) $row->company_id);
            }

            foreach ($normalizedExplicit as $nodeId) {
                $key = 'node:'.$nodeId;
                if (! isset($seenKeys[$key])) {
                    $seenKeys[$key] = true;
                    $targets[] = [
                        'target_type' => 'node',
                        'target_id' => $nodeId,
                        'company_id' => $nodeCompanyMap[$nodeId] ?? strtolower($defaultCompanyId),
                        'node_id' => $nodeId,
                    ];
                }
            }
        }

        // Acquire xact advisory locks on all target/node IDs in sorted order to serialize with concurrent PlaceLegalHoldAction
        $lockIds = [];
        foreach ($targets as $t) {
            $lockIds[$t['target_id']] = true;
            if ($t['node_id'] !== null) {
                $lockIds[$t['node_id']] = true;
            }
        }
        $sortedLockIds = array_keys($lockIds);
        sort($sortedLockIds, SORT_STRING);
        foreach ($sortedLockIds as $lockId) {
            $tx->selectOne(
                'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                ['files:erasure_hold:'.strtolower($accountId).':'.$lockId],
                false,
            );
        }

        return $targets;
    }

    /** @return array{array, array} Targets to shred, then targets to quarantine. */
    public static function classify(string $accountId, array $targets, Closure $evaluateCompanyHolds): array
    {
        /** @var array<string, list<array{target_type: string, target_id: string}>> $evalByCompany */
        $evalByCompany = [];
        foreach ($targets as $target) {
            $cid = $target['company_id'];
            $evalByCompany[$cid][] = ['target_type' => $target['target_type'], 'target_id' => $target['target_id']];
            if ($target['node_id'] !== null && $target['node_id'] !== $target['target_id']) {
                $evalByCompany[$cid][] = ['target_type' => 'node', 'target_id' => $target['node_id']];
            }
        }

        $holdResults = [];
        foreach ($evalByCompany as $targetCompanyId => $companyEvalTargets) {
            $companyResults = $evaluateCompanyHolds($accountId, $targetCompanyId, $companyEvalTargets);
            foreach ($companyEvalTargets as $evalTarget) {
                $key = $evalTarget['target_type'].':'.$evalTarget['target_id'];
                $evaluation = $companyResults[$key] ?? null;
                if (! is_bool($evaluation['held'] ?? null)) {
                    throw new LogicException(sprintf(
                        'Phase 1 legal hold evaluation must return a boolean held decision for company %s and target %s.',
                        $targetCompanyId,
                        $key,
                    ));
                }

                $holdResults[$targetCompanyId][$key] = $evaluation;
            }
        }

        $shredTargets = [];
        $blockedItems = [];
        foreach ($targets as $target) {
            $primaryKey = $target['target_type'].':'.$target['target_id'];
            $companyResults = $holdResults[$target['company_id']];
            $primaryEval = $companyResults[$primaryKey];
            $nodeEval = ($target['node_id'] !== null && $target['node_id'] !== $target['target_id'])
                ? $companyResults['node:'.$target['node_id']]
                : ['held' => false, 'hold_ids' => []];

            $blockingHoldIds = array_values(array_unique([
                ...$primaryEval['hold_ids'],
                ...$nodeEval['hold_ids'],
            ]));

            if ($primaryEval['held'] || $nodeEval['held'] || $blockingHoldIds !== []) {
                $blockedItems[] = [
                    'target_type' => $target['target_type'],
                    'target_id' => $target['target_id'],
                    'company_id' => $target['company_id'],
                    'blocking_hold_ids' => $blockingHoldIds,
                ];
            } else {
                $shredTargets[] = [
                    'target_type' => $target['target_type'],
                    'target_id' => $target['target_id'],
                    'company_id' => $target['company_id'],
                ];
            }
        }

        return [$shredTargets, $blockedItems];
    }
}
