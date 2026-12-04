<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use Illuminate\Support\Str;
use LogicException;

final readonly class FlexCrmNodeDeletionGuard implements NodeDeletionGuard
{
    public function __construct(private LegalHoldRepository $holds, private DrivePurgeUploadGuard $uploads) {}

    public function assertCanDelete(DriveContext $context): void
    {
        $tenant = (string) $context->tenantId;
        $drive = (string) $context->driveId;
        $nodes = array_map(strval(...), $context->nodeIds);
        if (!Str::isUuid($tenant) || !Str::isUuid($drive) || array_filter($nodes, static fn (string $id): bool => !Str::isUuid($id)) !== []) {
            throw NodeDeletionBlockedException::forOperation($context->operation, 'legal_hold_custody_unavailable');
        }

        try {
            $blocked = $this->holds->blocksDeletion($tenant, $drive, $nodes);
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
