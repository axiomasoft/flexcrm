<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgLegalHoldRepository;
use Illuminate\Support\Str;
use Vaulter\Drive\Contracts\Deletion\DriveContext as VaultDriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard as VaultDeletionGuard;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException as VaultDeletionBlocked;
use LogicException;

final readonly class FlexCrmNodeDeletionGuard implements NodeDeletionGuard, VaultDeletionGuard
{
    public function __construct(private LegalHoldRepository $holds, private DrivePurgeUploadGuard $uploads) {}

    public function assertCanDelete(DriveContext|VaultDriveContext $context): void
    {
        if ($context instanceof VaultDriveContext) {
            try {
                $this->assertCanDelete(new DriveContext(
                    (string) $context->tenantId, (string) $context->driveId,
                    array_map(strval(...), $context->nodeIds), $context->operation,
                ));
            } catch (NodeDeletionBlockedException) {
                throw VaultDeletionBlocked::forOperation($context->operation, 'custody_active');
            }

            return;
        }
        $tenant = (string) $context->tenantId;
        $drive = (string) $context->driveId;
        $nodes = array_map(strval(...), $context->nodeIds);
        if (!Str::isUuid($tenant) || !Str::isUuid($drive) || array_filter($nodes, static fn (string $id): bool => !Str::isUuid($id)) !== []) {
            throw NodeDeletionBlockedException::forOperation($context->operation, 'legal_hold_custody_unavailable');
        }

        try {
            // DeleteFileRevisionAction locks and rejects the exact keep_forever row
            // before this callback. Do not block pruning unrelated unpinned versions.
            // Reversible trash preserves legal custody. Purge and every destructive
            // operation must check legal holds even when there are no attachment pins.
            $blocked = $this->holds instanceof PgLegalHoldRepository
                ? $this->holds->blocksDeletion($tenant, $drive, $nodes,
                    includePins: $context->operation !== 'revision.delete',
                    reversibleTrash: $context->operation === 'node.trash' && $nodes !== [])
                : $this->holds->blocksDeletion($tenant, $drive, $nodes);
        } catch (LogicException) {
            throw NodeDeletionBlockedException::forOperation($context->operation, 'legal_hold_custody_unavailable');
        }
        if ($blocked) {
            throw NodeDeletionBlockedException::forOperation($context->operation, 'legal_hold_active');
        }
        if (in_array($context->operation, ['drive.delete', 'drive.purge'], true)) {
            $this->uploads->assertDrained($context);
        }
    }
}
