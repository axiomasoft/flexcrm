<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\OrgStructure\Application\OrgUserSyncService;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;

final readonly class OrgUserSyncConsumer implements ConsumerHandlerInterface
{
    public function __construct(
        private OrgUserSyncService $syncService,
    ) {}

    public function consumerName(): string
    {
        return 'crm-core';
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

        if ($envelope->producerCell !== 'control-plane' || $envelope->routingScope !== 'cross_plane'
            || count($payload) !== 2 || !is_string($identityId) || !is_int($profileVersion)) {
            throw new OrgValidationException('Invalid identity.profile.synced payload.');
        }

        $this->syncService->syncProfile($identityId, $profileVersion, eventAccountId: $envelope->accountId);
    }
}
