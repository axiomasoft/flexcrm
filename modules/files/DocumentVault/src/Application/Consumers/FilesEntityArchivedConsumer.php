<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmNodeDeletionGuard;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;

/**
 * Fenced outbox consumer (`S06`) handling `core.entity.archived.v1`, `core.entity.deleted.v1`,
 * and `org.employee.offboarded.v1` (freezing PersonalDrive auto-purge while retaining custodian read).
 */
final readonly class FilesEntityArchivedConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.entity_archived';

    public function __construct(
        private DriveRepository $drives,
        private ?NodeRepository $nodes = null,
        private ?LegalHoldRepository $holds = null,
        private ?FlexCrmNodeDeletionGuard $deletionGuard = null,
    ) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        IdleTxGuard::assertZeroTransactions();

        $envelope = $delivery->envelope;
        $payload = $envelope->payload;
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');

        if (str_starts_with($envelope->eventType, 'org.employee.offboarded')) {
            $userId = (string) ($payload['user_id'] ?? $envelope->originScopeId);
            if ($companyId !== '' && $userId !== '') {
                $this->drives->markFrozenOnOffboard($envelope->accountId, $companyId, $userId);
            }

            return;
        }

        if (! str_starts_with($envelope->eventType, 'core.entity.archived')
            && ! str_starts_with($envelope->eventType, 'core.entity.deleted')) {
            return;
        }

        $entityType = (string) ($payload['entity_type'] ?? $envelope->originScopeType);
        $entityId = (string) ($payload['entity_id'] ?? $envelope->originScopeId);
        if ($companyId === '' || $entityType === '' || $entityId === '') {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Entity archive/delete event requires company_id, entity_type, and entity_id.');
        }

        if (str_starts_with($envelope->eventType, 'core.entity.deleted')) {
            $drive = $this->drives->findByEntity($envelope->accountId, $companyId, $entityType, $entityId);
            if ($drive !== null) {
                if (($drive['legal_hold_active'] ?? false) === true) {
                    throw DocumentVaultProblems::legalHoldLocked('402-FZ LegalHold blocks deleting archived entity drive.');
                }
                $driveId = (string) ($drive['drive_id'] ?? $drive['id'] ?? '');
                if ($driveId !== '') {
                    $guard = $this->deletionGuard ?? new FlexCrmNodeDeletionGuard($this->holds, $this->nodes);
                    $guard->assertCanDelete($envelope->accountId, $companyId, $driveId, []);
                }
            }
        }

        $this->drives->archiveEntityDrive($envelope->accountId, $companyId, $entityType, $entityId);
    }
}
