<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Contracts\AuditAnchor;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditMerkleTree;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use FlexCrm\Modules\Audit\Domain\AuditSignedHead;
use RuntimeException;

final readonly class AuditMerkleSealer
{
    public function __construct(
        private AuditLogRepository $log,
        private AuditSeals $seals,
        private AuditPartitions $partitions,
        private AuditSigner $signer,
        private AuditAnchor $anchor,
        private AuditCanonicalRow $canonical,
    ) {}

    public function seal(ScopeContext $scope): bool
    {
        $pending = $this->seals->pending($scope);
        if ($pending !== null) {
            return $this->publish($scope, $pending);
        }

        // Capture the global head before reading any partition cursor. Staging compares it again under a transaction lock.
        // Older months stay sealed: a later seal cannot commit while an earlier insert is still below xmin.
        $previous = $this->seals->latestChainHash($scope);
        foreach ($this->fromLatestSeal($this->partitions->attached(), $this->seals->latestPartition($scope)) as $partition) {
            $rows = $this->log->poll($scope, $this->seals->cursor($scope, $partition), 10000, $partition);
            if ($rows === []) {
                continue;
            }
            $plan = $this->plan($scope->accountId, $partition, $rows, $previous);

            return $this->seals->stage($scope, $plan) && $this->publish($scope, $plan);
        }

        return false;
    }

    /**
     * @param list<AuditPartition> $attached
     * @return list<AuditPartition>
     */
    private function fromLatestSeal(array $attached, ?string $latest): array
    {
        if ($latest === null) {
            return $attached;
        }
        foreach ($attached as $index => $partition) {
            if ($partition->name >= $latest) {
                // Keep one preceding attached partition in the window so a late insert across
                // a month boundary (e.g. minor wall-clock skew) is still sealed instead of orphaned.
                return array_slice($attached, max(0, $index - 1));
            }
        }

        return $attached;
    }

    private function plan(string $accountId, AuditPartition $partition, array $rows, string $previous): array
    {
        $leaves = array_map($this->canonical->verifiedLeaf(...), $rows);
        $root = (new AuditMerkleTree($leaves))->root();
        $first = $rows[0];
        $last = $rows[count($rows) - 1];

        return [
            'head' => [
                'account_id' => $accountId,
                'partition_name' => $partition->name,
                'tx_id_min' => $first['tx_id'],
                'tx_id_max' => $last['tx_id'],
                'seq_min' => $first['seq'],
                'seq_max' => $last['seq'],
                'leaf_count' => count($rows),
                'merkle_root' => bin2hex($root),
                'prev_chain_hash' => $previous,
                'chain_hash' => hash('sha256', AuditSignedHead::digest($previous).$root),
            ],
            'leaves' => array_map(static fn (array $row): array => [
                'event_id' => $row['id'], 'created_at' => $row['created_at'],
                'company_id' => $row['company_id'], 'leaf_hash' => $row['leaf_hash'],
            ], $rows),
        ];
    }

    private function publish(ScopeContext $scope, array $plan): bool
    {
        $head = $plan['head'];
        $tree = new AuditMerkleTree(array_map(
            static fn (array $leaf): string => AuditSignedHead::digest($leaf['leaf_hash']),
            $plan['leaves'],
        ));
        if ($head['account_id'] !== $scope->accountId || $head['leaf_count'] !== count($plan['leaves']) || !hash_equals($head['merkle_root'], bin2hex($tree->root()))
            || !hash_equals($head['chain_hash'], hash('sha256', AuditSignedHead::digest($head['prev_chain_hash']).$tree->root()))) {
            throw new RuntimeException('Stored audit seal intent failed verification.');
        }
        $payload = AuditSignedHead::payload($this->canonical, $head);
        $signature = $this->seals->stagedSignature($scope, $plan)
            ?? $this->seals->stagedSignature($scope, $plan, $this->signer->sign($payload));
        if ($signature === null) {
            return false;
        }
        $ref = $this->anchor->anchor($scope->accountId.':'.$head['chain_hash'], $payload, $signature);
        $members = [];
        foreach ($plan['leaves'] as $index => $leaf) {
            unset($leaf['leaf_hash']);
            $members[] = $leaf + ['leaf_index' => $index, 'inclusion_path' => array_map(bin2hex(...), $tree->path($index))];
        }

        return $this->seals->finish($scope, $plan, $signature, $ref, $members);
    }
}
