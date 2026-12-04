<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;

/**
 * Fenced outbox consumer (`S06`) handling `core.entity.merged.v1`: moves source entity files into
 * `Merged_<short_id>_<date>` folder inside the surviving target EntityDrive.
 */
final readonly class FilesEntityMergedConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.entity_merged';

    public function __construct(
        private DriveRepository $drives,
        private NodeRepository $nodes,
    ) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        IdleTxGuard::assertZeroTransactions();

        $envelope = $delivery->envelope;
        if (! str_starts_with($envelope->eventType, 'core.entity.merged')) {
            return;
        }

        $payload = $envelope->payload;
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');
        $entityType = (string) ($payload['entity_type'] ?? $envelope->originScopeType);
        $sourceEntityId = (string) ($payload['source_entity_id'] ?? $envelope->originScopeId);
        $targetEntityId = (string) ($payload['target_entity_id'] ?? '');

        if ($companyId === '' || $sourceEntityId === '' || $targetEntityId === '') {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Merge event requires source_entity_id and target_entity_id.');
        }

        $sourceDrive = $this->drives->findByEntity($envelope->accountId, $companyId, $entityType, $sourceEntityId);
        $targetDrive = $this->drives->findByEntity($envelope->accountId, $companyId, $entityType, $targetEntityId);
        if ($sourceDrive === null || $targetDrive === null) {
            return;
        }

        $shortId = substr(str_replace('-', '', $sourceEntityId), 0, 8);
        $dateTag = $envelope->occurredAt->format('Y-m-d');
        $mergeFolderName = sprintf('Merged_%s_%s', $shortId, $dateTag);

        $targetDriveId = (string) ($targetDrive['drive_id'] ?? $targetDrive['id']);
        $targetRootId = isset($targetDrive['root_node_id']) ? (string) $targetDrive['root_node_id'] : null;

        $mergeFolder = $this->nodes->createFolder(
            accountId: $envelope->accountId,
            companyId: $companyId,
            driveId: $targetDriveId,
            parentId: $targetRootId,
            name: $mergeFolderName,
            createdByUserId: $envelope->actorId ?? $envelope->accountId,
        );
        $mergeFolderId = (string) ($mergeFolder['id'] ?? $mergeFolder['node_id']);

        $sourceDriveId = (string) ($sourceDrive['drive_id'] ?? $sourceDrive['id']);
        $afterId = null;
        $seenCursors = [];
        do {
            $children = $this->nodes->listChildren($envelope->accountId, $companyId, $sourceDriveId, null, $afterId, 100);
            foreach ($children['items'] as $child) {
                $childId = (string) ($child['id'] ?? $child['node_id'] ?? '');
                if ($childId !== '') {
                    $_ = $this->nodes->moveNode(
                        accountId: $envelope->accountId,
                        companyId: $companyId,
                        nodeId: $childId,
                        targetDriveId: $targetDriveId,
                        targetParentId: $mergeFolderId,
                    );
                }
            }
            $nextCursor = $children['next_cursor'] ?? null;
            if ($nextCursor === null || $nextCursor === '' || isset($seenCursors[$nextCursor])) {
                break;
            }
            $seenCursors[$nextCursor] = true;
            $afterId = $nextCursor;
        } while (true);
    }
}
