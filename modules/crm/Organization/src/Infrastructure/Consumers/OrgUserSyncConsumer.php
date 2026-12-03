<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Consumers;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Organization\Application\OrgUserSyncService;

final readonly class OrgUserSyncConsumer implements ConsumerHandlerInterface
{
    public function __construct(
        private OrgUserSyncService $syncService,
    ) {}

    public function consumerName(): string
    {
        return 'crm';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $envelope = $delivery->envelope;
        if ($envelope->eventType !== 'identity.profile.synced') {
            return;
        }

        $payload = $envelope->payload;
        $identityId = $payload['identity_id'] ?? null;
        $profileVersion = $payload['profile_version'] ?? null;

        if ($envelope->producerCell !== 'central' || $envelope->routingScope !== 'cross_plane'
            || count($payload) !== 2 || !is_string($identityId) || !is_int($profileVersion)) {
            throw OrganizationProblems::validationFailed('Invalid identity.profile.synced payload.');
        }

        $this->syncService->syncProfile($identityId, $profileVersion, eventAccountId: $envelope->accountId);
    }
}
