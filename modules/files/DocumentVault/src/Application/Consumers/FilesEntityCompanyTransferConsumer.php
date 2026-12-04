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
 * Fenced outbox consumer (`S06`) handling `core.entity.company_transferred.v1` with mandatory
 * `402-ФЗ` pre-flight LegalHold check (`423 blocked_by_legal_hold`).
 */
final readonly class FilesEntityCompanyTransferConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.entity_company_transfer';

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
        if (! str_starts_with($envelope->eventType, 'core.entity.company_transferred')) {
            return;
        }

        $payload = $envelope->payload;
        $entityType = (string) ($payload['entity_type'] ?? $envelope->originScopeType);
        $entityId = (string) ($payload['entity_id'] ?? $envelope->originScopeId);
        $fromCompanyId = (string) ($payload['from_company_id'] ?? $envelope->scopeId ?? '');
        $toCompanyId = (string) ($payload['to_company_id'] ?? '');

        if ($fromCompanyId === '' || $toCompanyId === '' || $entityType === '' || $entityId === '') {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Company transfer event requires from_company_id and to_company_id.');
        }

        $drive = $this->drives->findByEntity($envelope->accountId, $fromCompanyId, $entityType, $entityId);
        if ($drive === null) {
            return;
        }

        $driveId = (string) ($drive['drive_id'] ?? $drive['id'] ?? '');
        if (($drive['legal_hold_active'] ?? false) === true) {
            throw DocumentVaultProblems::legalHoldLocked('402-FZ LegalHold blocks transferring entity drive across companies.');
        }

        if ($driveId !== '') {
            $guard = $this->deletionGuard ?? new FlexCrmNodeDeletionGuard($this->holds, $this->nodes);
            $guard->assertCanDelete($envelope->accountId, $fromCompanyId, $driveId, []);
        }

        $this->drives->transferEntityCompany(
            accountId: $envelope->accountId,
            fromCompanyId: $fromCompanyId,
            toCompanyId: $toCompanyId,
            entityType: $entityType,
            entityId: $entityId,
        );
    }
}
