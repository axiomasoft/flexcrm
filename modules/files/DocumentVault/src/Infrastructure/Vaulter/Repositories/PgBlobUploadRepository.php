<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\DocumentVault\Contracts\BlobUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\VaultBlob;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Domain\Crypto\BlobDataKey;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterBlob;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use RuntimeException;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;

final readonly class PgBlobUploadRepository implements BlobUploadRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    public function reserve(VaultScope $scope, string $address, string $digest, int $size, array $key): VaultBlob
    {
        $context = FilesScope::context($scope);

        return $this->transaction->run($this->database->connection('pgsql'), $context, function (Connection $db) use ($context, $address, $digest, $size, $key): VaultBlob {
            $db->table('files.v_blobs')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $context->scopeId,
                'scope_key' => 'tenant:'.$context->scopeId,
                'dedup_scope' => 'tenant',
                'sha256' => $digest,
                'size_bytes' => $size,
                'storage_key' => $address,
                'disk' => 'vaulter_s3',
                'encryption_key_id' => $key['key_id'],
                'wrapped_dek' => BlobDataKey::encode($key['wrapped_dek']),
            ]);
            $row = Blob::query()->where('scope_key', 'tenant:'.$context->scopeId)->where('sha256', $digest)->lockForUpdate()->firstOrFail();
            if ($row->size_bytes !== $size || $row->storage_key !== $address || $row->disk !== 'vaulter_s3'
                || $row->wrapped_dek === null || !$row->isIntact()
                || !in_array($row->status, [BlobStatus::Pending, BlobStatus::Committed, BlobStatus::Tombstoned], true)) {
                throw new RuntimeException('Vault blob state does not admit a commit.');
            }

            return VaulterBlob::describe($row);
        });
    }

    public function commit(VaultScope $scope, VaultBlob $intent, array $identity): void
    {
        $context = FilesScope::context($scope);
        $this->transaction->run($this->database->connection('pgsql'), $context, function (Connection $db) use ($context, $intent, $identity): void {
            $query = $db->table('files.v_blobs')->where('tenant_id', $context->scopeId)->where('id', $intent->id)
                ->where('storage_key', $intent->storageKey);
            $current = (clone $query)->lockForUpdate()->first();
            if ($current === null || $current->integrity_failed_at !== null
                || !in_array($current->status, ['pending', 'committed', 'tombstoned'], true)
                || ($current->storage_version !== null && ($current->storage_version !== $identity['version'] || $current->etag !== $identity['etag']))) {
                throw new RuntimeException('Vault CAS intent changed during storage promotion.');
            }
            if ($current->status !== BlobStatus::Committed->value) {
                if (!BlobStatus::from($current->status)->canTransitionTo(BlobStatus::Committed)) {
                    throw new RuntimeException('Vault CAS intent changed during storage promotion.');
                }
                $affected = $this->stateGuard->runGuarded('vaulter.blob.commit', ['files.v_blobs'],
                    fn () => $query->where('status', $current->status)->update([
                        'status' => BlobStatus::Committed->value,
                        'storage_version' => $identity['version'],
                        'etag' => $identity['etag'],
                        'committed_at' => $current->committed_at ?? now(),
                        'delete_after_at' => null,
                    ]), $db);
                if ($affected !== 1) {
                    throw new RuntimeException('Vault CAS intent changed during storage promotion.');
                }
            }
        });
    }
}
