<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterBlob;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

final readonly class PreparedBlobStore implements BlobStore
{
    public function __construct(private DatabaseManager $database, private TenantSqlGuard $guard, private BlobReader $reader) {}

    public function commit(mixed $stream, BlobScope $scope, ?string $disk = null): BlobSnapshot
    {
        throw new LogicException('Vault uploads require pre-scanned staged content.');
    }

    public function commitStaged(StagedObject $staged, BlobScope $scope, ?string $disk = null): BlobSnapshot
    {
        $db = $this->database->connection('pgsql');
        $tenant = $this->guard->context($db)->scopeId;
        if ($scope->tenantId() !== $tenant || ($disk !== null && $disk !== 'vaulter_s3')) {
            throw new LogicException('Vault CAS is confined to the active company and bucket.');
        }
        $row = Blob::query()->where('scope_key', $scope->key())->where('sha256', $staged->sha256())
            ->where('disk', 'vaulter_s3')->where('status', BlobStatus::Committed->value)->lockForUpdate()->first();
        if ($row === null || $row->size_bytes !== $staged->sizeBytes() || !$row->isIntact() || $row->wrapped_dek === null || $row->storage_version === null) {
            throw new LogicException('Vault CAS has no verified object for these staged bytes.');
        }

        return BlobSnapshot::fromModel($row);
    }

    public function read(BlobSnapshot|int|string $blob): mixed
    {
        $row = Blob::query()->whereKey($blob instanceof BlobSnapshot ? $blob->id : $blob)->where('status', BlobStatus::Committed->value)->first();

        return $row === null ? null : $this->reader->open(VaulterBlob::describe($row));
    }
}
