<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use Closure;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Application\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;

/**
 * Fenced outbox consumer (`S06`) handling `access.acl.changed.v1`, `access.role.*`, and `access.assignment.*`.
 *
 * Updates `files.acl_principal_memberships` and `files.entity_acl_mirrors` via Principal-Group URNs,
 * publishes compact deltas to Redis `acl:principal:sync`, and bumps 4-vector `pv` (< 200ms WS disconnect).
 */
final readonly class FilesAclPrincipalSyncConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.acl_principal_sync';

    private const string URN_PATTERN = '/\Aurn:flex:(?:project:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}:(?:owner|moderator|member|guest)|org:dept:[A-Za-z0-9_.-]+(?::[A-Za-z0-9_.*-]+)?)\z/i';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param Closure(array<string, mixed>): array{applied: bool, vector: array{rev_epoch: int, role_epoch: int, seat_policy_epoch: int, acl_epoch: int}, revoked_user_ids: list<string>} $principalUpdater
     * @param ?Closure(): bool $isTransactionOpen
     */
    public function __construct(
        private Closure $principalUpdater,
        private FourVectorPermissionVersionService $pvService = new FourVectorPermissionVersionService(),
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
        $eventType = $envelope->eventType;
        if (! str_starts_with($eventType, 'access.acl.changed')
            && ! str_starts_with($eventType, 'access.role.')
            && ! str_starts_with($eventType, 'access.assignment.')) {
            return;
        }

        $payload = $envelope->payload;
        $accountId = (string) ($payload['account_id'] ?? $envelope->accountId);
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');
        if (preg_match(self::UUID_PATTERN, $accountId) !== 1 || preg_match(self::UUID_PATTERN, $companyId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Access principal sync event requires valid account_id and company_id.');
        }

        /** @var list<string> $principalUrns */
        $principalUrns = [];
        foreach ((array) ($payload['principal_urns'] ?? (isset($payload['principal_urn']) ? [$payload['principal_urn']] : [])) as $urn) {
            $urnStr = (string) $urn;
            if (preg_match(self::URN_PATTERN, $urnStr) !== 1) {
                throw DocumentVaultProblems::fromCode('invalid_principal_urn', 422, detail: sprintf('Invalid Principal-Group URN "%s".', $urnStr));
            }
            $principalUrns[] = $urnStr;
        }

        $actorUserId = isset($payload['actor_user_id']) ? (string) $payload['actor_user_id'] : null;
        $aclEpoch = max(1, (int) ($payload['acl_epoch'] ?? $payload['role_epoch'] ?? $payload['policy_epoch'] ?? 1));
        $isRevocation = str_contains($eventType, 'revoked') || str_contains($eventType, 'archived');

        $result = ($this->principalUpdater)([
            'event_type' => $eventType,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'role_id' => $payload['role_id'] ?? null,
            'actor_user_id' => $actorUserId,
            'principal_urns' => array_values(array_unique($principalUrns)),
            'acl_epoch' => $aclEpoch,
            'revoked' => $isRevocation,
        ]);

        if (! ($result['applied'] ?? false)) {
            return;
        }

        /** @var list<string> $revokedUsers */
        $revokedUsers = $result['revoked_user_ids'] ?? ($isRevocation && $actorUserId !== null ? [$actorUserId] : []);
        $coordinate = str_starts_with($eventType, 'access.role.') ? 'role_epoch' : 'acl_epoch';

        $_ = $this->pvService->bumpAndNotify(
            accountId: $accountId,
            companyId: $companyId,
            coordinate: $coordinate,
            currentVector: $result['vector'],
            revokedUserIds: $revokedUsers,
            principalUrns: $principalUrns,
            aclVersion: $aclEpoch,
        );
    }
}
