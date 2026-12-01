<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookEventProjection;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;

final class OutboundWebhookProjection implements WebhookEventProjection
{
    public function project(ScopeContext $scope, EventEnvelope $event, ?string $role): ?array
    {
        if ($scope->accountId !== $event->accountId || $scope->scopeId !== $event->scopeId
            || $event->schemaVersion !== 1 || !in_array($event->eventType, WebhookControl::EVENT_TYPES, true)
            || ($role !== null && $role !== $event->activeRoleId)) {
            return null;
        }

        // Export the metadata contract only. Payload fields may contain private content or references.
        return [
            'event_id' => $event->eventId,
            'event_type' => $event->eventType,
            'schema_version' => $event->schemaVersion,
            'occurred_at' => $event->occurredAt->format(DATE_ATOM),
        ];
    }
}
