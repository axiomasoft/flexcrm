<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveAction;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;

/**
 * Fenced outbox consumer (`S06`) provisioning entity drives on `core.entity.created.v1`.
 */
final readonly class EagerEntityDriveProvisionConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.eager_entity_drive_provision';
    private const string DRIVE_NS = '018f1500-0000-7000-8000-00000000d417';
    private const string ROOT_NS = '018f1500-0000-7000-8000-00000000r007';

    public function __construct(
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        IdleTxGuard::assertZeroTransactions();

        $envelope = $delivery->envelope;
        if (! str_starts_with($envelope->eventType, 'core.entity.created')) {
            return;
        }

        $payload = $envelope->payload;
        $entityType = (string) ($payload['entity_type'] ?? $envelope->originScopeType);
        $entityId = (string) ($payload['entity_id'] ?? $envelope->originScopeId);
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');
        $rawProfile = (string) ($payload['drive_profile'] ?? 'entity_drive');

        if ($companyId === '' || $entityType === '' || $entityId === '') {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Entity creation event lacks company or entity identifiers.');
        }

        $profile = $this->guard->resolveProfile($rawProfile);
        $seedInput = $envelope->accountId.':'.$companyId.':'.$profile->profileCode.':'.$entityType.':'.strtolower($entityId);

        /** @var list<string> $seedFolders */
        $seedFolders = isset($payload['seed_folders']) && is_array($payload['seed_folders'])
            ? array_values(array_map('strval', $payload['seed_folders']))
            : $profile->defaultSubfolders;

        /** @var list<string> $principalUrns */
        $principalUrns = isset($payload['principal_urns']) && is_array($payload['principal_urns'])
            ? array_values(array_map('strval', $payload['principal_urns']))
            : [];

        $_ = $this->drives->ensureEntityDrive(
            accountId: $envelope->accountId,
            companyId: $companyId,
            profileCode: $profile->profileCode,
            entityType: $entityType,
            entityId: strtolower($entityId),
            deterministicDriveId: EnsureEntityDriveAction::uuidV5(self::DRIVE_NS, $seedInput),
            rootFolderId: EnsureEntityDriveAction::uuidV5(self::ROOT_NS, $seedInput),
            seedFolders: $seedFolders,
            principalUrns: $principalUrns,
            aclSeq: max(1, (int) ($payload['acl_seq'] ?? 1)),
        );
    }
}
