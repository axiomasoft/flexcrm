<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AclCommitFence;
use FlexCrm\Modules\DocumentVault\Domain\Acl\OrgProjectionRepository;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class FilesOrgAclConsumer implements ConsumerHandlerInterface
{
    public function __construct(
        private VerifiedAclDeliveryContext $context,
        private OrgProjectionRepository $projections,
        private AclCommitFence $fence,
    ) {}

    public function consumerName(): string
    {
        return 'files';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        if (!str_starts_with($event->eventType, 'org.') && !str_starts_with($event->eventType, 'access.role.')
            && $event->eventType !== 'access.active_role.switched') {
            return;
        }

        $scope = $this->context->scope($delivery);
        if ($event->producerCell !== 'crm' || $event->routingScope !== 'intra_account'
            || $scope->accountId !== $event->accountId || $scope->scopeId === null
            || $scope->scopeId !== $event->scopeId || $scope->scopeId !== ($event->payload['company_id'] ?? null)) {
            throw new InvalidArgumentException('Files organization delivery has invalid provenance.');
        }

        if ($event->eventType === 'access.active_role.switched') {
            $user = $event->payload['user_id'] ?? null;
            if (!is_string($user) || !Str::isUuid($user)) {
                throw new InvalidArgumentException('Role switch is missing a user ID.');
            }
            $this->fence->publish($scope->scopeId, $user);

            return;
        }
        $roleSlug = in_array($event->eventType, ['access.role.created', 'access.role.updated'], true)
            ? $this->context->roleSlug($delivery) : null;
        $this->projections->apply($scope, $event, $roleSlug);
    }
}
