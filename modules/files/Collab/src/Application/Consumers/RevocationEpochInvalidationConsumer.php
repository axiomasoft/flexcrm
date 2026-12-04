<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Consumers;

use Closure;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionRunner;

/**
 * Fenced outbox consumer (`S06`) handling `identity.revocation_epoch.bumped.v1`
 * to sever active WebSocket/MCP sessions and invalidate permission caches (`< 200ms`).
 */
final readonly class RevocationEpochInvalidationConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'collab.revocation_epoch_invalidation';

    /**
     * @param ?Closure(string, string, int): void $sessionRevoker
     * @param ?Closure(): bool $isTransactionOpen
     */
    public function __construct(
        private PermissionVersionRunner $runner,
        private ?Closure $sessionRevoker = null,
        private ?Closure $isTransactionOpen = null,
    ) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw CollabProblems::fromCode('transaction_active_during_io', 503, retryable: true, detail: 'S04 violation: revocation consumer requires idle connection.');
        }

        $envelope = $delivery->envelope;
        if (! str_starts_with($envelope->eventType, 'identity.revocation_epoch.bumped')) {
            return;
        }

        $payload = $envelope->payload;
        $actorUserId = (string) ($payload['actor_user_id'] ?? '');
        $revEpoch = (int) ($payload['rev_epoch'] ?? 0);
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');

        if (! PermissionScope::isUuid($actorUserId) || $revEpoch < 1) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: 'Revocation epoch event requires valid actor_user_id and rev_epoch >= 1.');
        }

        if (PermissionScope::isUuid($companyId)) {
            $scope = PermissionScope::forVector('subject', $actorUserId, 'org_user');
            $this->runner->bump($companyId, $scope);
        }

        if ($this->sessionRevoker !== null) {
            ($this->sessionRevoker)($envelope->accountId, $actorUserId, $revEpoch);
        }
    }
}
