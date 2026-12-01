<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Outbox;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use LogicException;

final readonly class DeactivationWakeupPublisher implements OrgOutboxPort
{
    public function __construct(private OrgOutboxPort $outbox, private ScopedDatabasePort $database, private WorkflowWakeups $wakeups) {}

    public function publish(OrgActorContext $context, DomainEvent $event, int $orderingSeq, int $revision,
        ?string $scopeId = null, array $consumers = []): void
    {
        $this->outbox->publish($context, $event, $orderingSeq, $revision, $scopeId, $consumers);
        if ($event->eventType() !== 'org.user.deactivated') {
            return;
        }
        $payload = $event->payload();
        $user = $payload['user_id'] ?? null;
        $scope = $this->database->scope();
        if (!ApprovalSpec::uuid($user) || $scopeId === null || $scope->scopeId !== $scopeId || $scope->accountId !== $context->accountId
            || ($payload['company_id'] ?? null) !== $scopeId) {
            throw new LogicException('User deactivation requires an admitted company and user.');
        }
        $this->wakeups->schedule($this->database->connection(), $scopeId, WakeupTypeRegistry::DeactivatedReroute,
            $event->eventId(), 'org.user', $user, $event->occurredAt());
    }
}
