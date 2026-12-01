<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\Deletion\DriveContext;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;

final readonly class DrivePurgeUploadGuard
{
    public function __construct(private VaulterDatabase $database) {}

    public function assertDrained(DriveContext $context): void
    {
        // Vaulter aborts open sessions through their storage driver inside the purge transaction.
        // Leave those sessions available to the upload cleanup workflow before marking the drive.
        if ($this->database->connection()->table('files.v_upload_sessions')->useWritePdo()
            ->where('tenant_id', $context->tenantId)->where('drive_id', $context->driveId)
            ->whereIn('status', ['initiated', 'uploading', 'assembled'])->exists()) {
            throw NodeDeletionBlockedException::forOperation($context->operation, 'upload_cleanup_pending');
        }
    }
}
