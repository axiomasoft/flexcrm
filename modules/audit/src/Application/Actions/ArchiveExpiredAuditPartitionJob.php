<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchiveCopy;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchives;
use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use FlexCrm\Modules\Audit\Contracts\AuditArchiveStorage;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use InvalidArgumentException;
use RuntimeException;

final readonly class ArchiveExpiredAuditPartitionJob
{
    public function __construct(
        private AuditArchives $archives,
        private AuditPartitions $partitions,
        private AuditArchiveCopy $copy,
        private AuditArchiveStorage $storage,
        private AuditSigner $signer,
        private AuditCanonicalRow $canonical,
    ) {}

    public function handle(ScopeContext $scope, int $retentionDays): int
    {
        if (!in_array($retentionDays, [90, 365, 1825], true)) {
            throw new InvalidArgumentException('An explicit audit.retention_days tariff is required.');
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $cutoff = $now->modify("-{$retentionDays} days");
        $partitions = [];
        foreach ([...$this->archives->pending($scope), ...$this->partitions->attached()] as $partition) {
            $partitions[$partition->name] = $partition;
        }

        $count = 0;
        foreach ($partitions as $partition) {
            if ($partition->to <= $cutoff && $this->archive($scope, $partition, (new DateTimeImmutable('@'.($now->getTimestamp() + $retentionDays * 86400 + 1))))) {
                $count++;
            }
        }

        return $count;
    }

    private function archive(ScopeContext $scope, AuditPartition $partition, DateTimeImmutable $lockUntil): bool
    {
        $manifest = $this->archives->manifest($scope, $partition);
        if ($manifest === null) {
            $plan = $this->archives->prepare($scope, $partition, $lockUntil);
            if ($plan === null) {
                return false;
            }
            $this->partitions->detach($partition);
            if ($this->archives->coverage($scope, $partition) !== array_diff_key($plan, ['lock_until' => true])) {
                throw new RuntimeException('Detached audit partition differs from its sealed coverage.');
            }
            $this->writeManifest($scope, $partition, $plan);
            $manifest = $this->archives->manifest($scope, $partition)
                ?? throw new RuntimeException('Signed audit archive manifest is missing.');
        }

        $signature = $manifest['ed25519_signature'];
        $keyId = $manifest['signing_key_id'];
        unset($manifest['ed25519_signature'], $manifest['signing_key_id']);
        if (!$this->signer->verify($keyId, $this->payload($scope, $manifest), $signature)) {
            throw new RuntimeException('Audit archive manifest signature is invalid.');
        }
        $this->storage->verify($manifest['s3_uri'], $manifest['sha256_zstd_jsonl'],
            new DateTimeImmutable($manifest['s3_object_lock_until']));
        $this->partitions->drop($partition);

        return true;
    }

    private function writeManifest(ScopeContext $scope, AuditPartition $partition, array $plan): void
    {
        $archive = $this->copy->copy($scope, $partition, $plan['row_count']);
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $archive);
            $sha256 = hash_final($hash);
            rewind($archive);
            $key = $scope->accountId.'/audit/'.$partition->name.'.jsonl.zst';
            $uri = $this->storage->store($key, $archive, $sha256, new DateTimeImmutable($plan['lock_until']));
            $manifest = [
                'partition_name' => $partition->name,
                'range_from' => $partition->from->format('Y-m-d\TH:i:s.u\Z'),
                'range_to' => $partition->to->format('Y-m-d\TH:i:s.u\Z'),
                'row_count' => $plan['row_count'],
                'final_seal_seq' => $plan['final_seal_seq'],
                's3_uri' => $uri,
                's3_object_lock_until' => $plan['lock_until'],
                'sha256_zstd_jsonl' => $sha256,
            ];
            $this->archives->record($scope, $manifest + $this->signer->sign($this->payload($scope, $manifest)));
        } finally {
            fclose($archive);
        }
    }

    private function payload(ScopeContext $scope, array $manifest): string
    {
        return $this->canonical->encode(['type' => 'flexcrm.audit.archive_manifest.v1', 'account_id' => $scope->accountId] + $manifest);
    }
}
