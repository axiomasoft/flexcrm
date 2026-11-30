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

        if (!is_string($identityId) || !is_int($profileVersion)) {
            throw new OrgValidationException('Invalid identity.profile.synced payload.');
        }

        $attributes = [];
        foreach (['email', 'full_name', 'locale', 'timezone'] as $field) {
            if (isset($payload[$field]) && is_string($payload[$field])) {
                $attributes[$field] = $payload[$field];
            }
        }
        foreach (['phone', 'avatar_url'] as $nullableField) {
            if (array_key_exists($nullableField, $payload) && ($payload[$nullableField] === null || is_string($payload[$nullableField]))) {
                $attributes[$nullableField] = $payload[$nullableField];
            }
        }

        $this->syncService->syncProfile($identityId, $profileVersion, $attributes);
    }
}
