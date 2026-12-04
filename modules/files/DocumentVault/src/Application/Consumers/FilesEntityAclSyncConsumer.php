<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use Closure;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Application\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;

/**
 * Fenced outbox consumer (`S06`) handling `core.entity.acl_changed.v1` (`CF-16`).
 *
 * Updates `files.entity_acl_mirrors` via CAS on `acl_version` and `files.acl_principal_memberships`
 * using Principal-Group URNs without duplicating ACL rows across 50,000 files, publishes compact
 * deltas to Redis `acl:principal:sync`, and bumps 4-vector `pv` (< 200ms WS disconnect).
 */
final readonly class FilesEntityAclSyncConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.entity_acl_sync';

    private const string URN_PATTERN = '/\Aurn:flex:(?:project:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}:(?:owner|moderator|member|guest)|org:dept:[A-Za-z0-9_.-]+(?::[A-Za-z0-9_.*-]+)?)\z/i';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param Closure(array<string, mixed>): array{applied: bool, current_acl_version: int, vector: array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int}} $casMirrorUpdater
     * @param ?Closure(string, string, list<string>, list<string>, list<string>, int): void $membershipSyncer
     * @param ?Closure(): bool $isTransactionOpen
     */
    public function __construct(
        private Closure $casMirrorUpdater,
        private FourVectorPermissionVersionService $pvService = new FourVectorPermissionVersionService(),
        private ?Closure $membershipSyncer = null,
        private ?Closure $isTransactionOpen = null,
    ) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw DocumentVaultProblems::fromCode('transaction_active_during_io', 503, retryable: true, detail: 'S04 violation: consumer entry requires idle connection.');
        }

        $envelope = $delivery->envelope;
        if (! str_starts_with($envelope->eventType, 'core.entity.acl_changed')) {
            return;
        }

        $payload = $envelope->payload;
        $accountId = (string) ($payload['account_id'] ?? $envelope->accountId);
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');
        $entityType = (string) ($payload['entity_type'] ?? $envelope->originScopeType);
        $entityId = (string) ($payload['entity_id'] ?? $envelope->originScopeId);
        $previousVersion = (int) ($payload['previous_acl_version'] ?? 0);
        $newVersion = (int) ($payload['new_acl_version'] ?? 0);

        if (preg_match(self::UUID_PATTERN, $accountId) !== 1
            || preg_match(self::UUID_PATTERN, $companyId) !== 1
            || preg_match(self::UUID_PATTERN, $entityId) !== 1
            || $entityType === ''
            || $newVersion < 1
            || $newVersion <= $previousVersion) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Invalid core.entity.acl_changed.v1 payload or acl_version.');
        }

        /** @var list<string> $principalUrns */
        $principalUrns = [];
        foreach ((array) ($payload['principal_urns'] ?? []) as $urn) {
            $urnStr = (string) $urn;
            if (preg_match(self::URN_PATTERN, $urnStr) !== 1) {
                throw DocumentVaultProblems::fromCode('invalid_principal_urn', 422, detail: sprintf('Invalid Principal-Group URN "%s".', $urnStr));
            }
            $principalUrns[] = $urnStr;
        }

        /** @var list<string> $addedActors */
        $addedActors = array_values(array_map('strval', (array) ($payload['added_actor_ids'] ?? [])));
        /** @var list<string> $revokedActors */
        $revokedActors = array_values(array_map('strval', (array) ($payload['revoked_actor_ids'] ?? [])));

        $casResult = ($this->casMirrorUpdater)([
            'account_id' => $accountId,
            'company_id' => $companyId,
            'entity_type' => $entityType,
            'entity_id' => strtolower($entityId),
            'previous_acl_version' => $previousVersion,
            'new_acl_version' => $newVersion,
            'principal_urns' => array_values(array_unique($principalUrns)),
            'grants_json' => (array) ($payload['grants_json'] ?? []),
        ]);

        if (! ($casResult['applied'] ?? false)) {
            return;
        }

        if ($this->membershipSyncer !== null && $principalUrns !== [] && ($addedActors !== [] || $revokedActors !== [])) {
            ($this->membershipSyncer)($accountId, $companyId, $principalUrns, $addedActors, $revokedActors, $newVersion);
        }

        $_ = $this->pvService->bumpAndNotify(
            accountId: $accountId,
            companyId: $companyId,
            coordinate: 'acl_epoch',
            currentVector: $casResult['vector'],
            revokedUserIds: $revokedActors,
            principalUrns: $principalUrns,
            entityType: $entityType,
            entityId: strtolower($entityId),
            aclVersion: $newVersion,
        );
    }
}
