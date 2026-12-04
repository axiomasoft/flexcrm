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
 * Fenced outbox consumer (`S06`) disconnecting active `vaulter-collab-hub` WebSocket sessions
 * within `< 200ms` upon role switch, AppSeat revocation, or effective permission change.
 */
final readonly class CollabSessionFenceConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'collab.session_fence';

    /** @var list<string> */
    private const array SUPPORTED_EVENTS = [
        'access.active_role.switched.v1',
        'entitlements.app_seat.revoked.v1',
        'files.acl.effective_permissions_changed.v1',
        'core.entity.acl_changed.v1',
        'access.acl.changed.v1',
    ];

    /**
     * @param ?Closure(string, string, list<string>, int): void $hubDisconnectPublisher
     * @param ?Closure(): bool $isTransactionOpen
     */
    public function __construct(
        private PermissionVersionRunner $runner,
        private ?Closure $hubDisconnectPublisher = null,
        private ?Closure $isTransactionOpen = null,
    ) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw CollabProblems::fromCode('transaction_active_during_io', 503, retryable: true, detail: 'S04 violation: WS fence consumer requires idle connection.');
        }

        $envelope = $delivery->envelope;
        if (! in_array($envelope->eventType, self::SUPPORTED_EVENTS, true)) {
            return;
        }

        $payload = $envelope->payload;
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');
        if (! PermissionScope::isUuid($companyId)) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: 'Collab session fence event requires a valid company_id UUID.');
        }

        $actorUserId = $payload['actor_user_id'] ?? $payload['user_id'] ?? null;
        $scope = is_string($actorUserId) && PermissionScope::isUuid($actorUserId)
            ? PermissionScope::forVector('subject', $actorUserId, 'org_user')
            : PermissionScope::forVector('global');

        $changed = $this->runner->bump($companyId, $scope);

        /** @var list<string> $revokedUsers */
        $revokedUsers = [];
        if (is_string($actorUserId) && PermissionScope::isUuid($actorUserId)) {
            $revokedUsers[] = $actorUserId;
        }
        foreach ((array) ($payload['revoked_user_ids'] ?? $payload['revoked_actor_ids'] ?? []) as $uid) {
            if (is_string($uid) && PermissionScope::isUuid($uid)) {
                $revokedUsers[] = $uid;
            }
        }
        $revokedUsers = array_values(array_unique($revokedUsers));

        if ($this->hubDisconnectPublisher !== null) {
            ($this->hubDisconnectPublisher)($envelope->accountId, $companyId, $revokedUsers, $changed->version);
        }
    }
}
