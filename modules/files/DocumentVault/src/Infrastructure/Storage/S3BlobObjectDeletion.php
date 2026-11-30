<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Storage;

use Aws\Exception\AwsException;
use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobDeletion;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Vaulter\Media\Cas\FlysystemStorageDriver;

final readonly class S3BlobObjectDeletion implements BlobObjectDeletion
{
    public function __construct(private DatabaseManager $database, private FlysystemStorageDriver $storage) {}

    public function delete(BlobDeletion $blob): void
    {
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);
        $disk = $this->storage->s3Disk($blob->disk) ?? throw new RuntimeException('Vault GC requires versioned S3 storage.');
        try {
            $disk->getClient()->deleteObject($this->storage->s3Address($disk, $blob->objectKey)
                + ['VersionId' => $blob->version] + FlysystemStorageDriver::requestOptions());
        } catch (AwsException $failure) {
            if ($failure->getAwsErrorCode() !== 'NoSuchVersion') {
                throw $failure;
            }
        }
    }

    public function exists(BlobDeletion $blob): bool
    {
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);

        return $this->storage->identify($blob->objectKey, $blob->disk, $blob->version) !== null
            || $this->storage->exists($blob->objectKey, $blob->disk);
    }
}
