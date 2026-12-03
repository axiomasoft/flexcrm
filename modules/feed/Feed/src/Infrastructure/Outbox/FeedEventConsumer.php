<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Outbox;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Feed\Application\Ports\ActivityStream;
use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Modules\Feed\Application\Ports\FeedEvents;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Domain\AckReminder;
use FlexCrm\Modules\Feed\Infrastructure\FeedWorkerScope;
use FlexCrm\Modules\Feed\Infrastructure\Jobs\FeedAnnouncementFanoutJob;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class FeedEventConsumer implements ConsumerHandlerInterface
{
    private const array MEMBERSHIP = ['org.department_member.added', 'org.department_member.removed', 'org.user.deactivated'];
    private const array ACTIVITY = [
        'crm.deal.created' => ['crm', 'crm', 'deal', 'deal_id'],
        'crm.deal.stage_changed' => ['crm', 'crm', 'deal', 'deal_id'],
        'tsk.task.created' => ['crm', 'crm', 'task', 'task_id'],
        'tsk.task.assigned' => ['crm', 'crm', 'task', 'task_id'],
        'tsk.task.completed' => ['crm', 'crm', 'task', 'task_id'],
        'vaulter.node.created' => ['files', 'vaulter', 'document', 'node_id'],
    ];

    public function __construct(
        private FeedWorkerScope $scopes,
        private FeedTransaction $transaction,
        private AnnouncementTargets $targets,
        private FeedEvents $events,
        private ActivityStream $activity,
        private TariffGatePort $tariffs,
        private ?FeedAnnouncementFanoutJob $fanout = null,
    ) {}

    public function consumerName(): string
    {
        return 'comms';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        $activity = self::ACTIVITY[$event->eventType] ?? null;
        $membership = in_array($event->eventType, self::MEMBERSHIP, true);
        $wakeup = $event->eventType === 'tasks.wakeup.due' && ($event->payload['wakeup_type'] ?? null) === AckReminder::TYPE;
        $announcement = $event->eventType === 'soc.post.published' && ($event->payload['is_mandatory_immediate'] ?? null) === true;
        if ($activity === null && !$membership && !$wakeup && !$announcement) {
            return;
        }

        $company = $event->scopeId;
        $expectedProducer = $announcement ? 'feed' : ($activity[0] ?? 'crm');
        if ($company === null || $event->routingScope !== 'intra_account' || $event->schemaVersion !== 1
            || $event->producerCell !== $expectedProducer || !$this->validOrigin($event, $company)
            || ($event->payload['company_id'] ?? $company) !== $company
            || $delivery->eventId !== $event->eventId) {
            throw new RuntimeException('Invalid company feed delivery.');
        }
        $scope = $this->scopes->forCompany($company, $event->accountId);
        if ($announcement) {
            $post = $this->uuid($event->payload['post_id'] ?? null);
            $this->fanout?->handle($scope, $post, $event->eventId);
        } elseif ($wakeup) {
            $this->remind($scope, $event);
        } elseif ($membership) {
            $user = $this->uuid($event->payload['user_id'] ?? null);
            $this->transaction->run($scope, fn () => $this->targets->syncMembership($event->eventType, $user, $company));
        } else {
            [, $domain, $entityType, $key] = $activity;
            $entity = $this->uuid($event->payload[$key] ?? null);
            $this->transaction->run($scope, fn () => $this->activity->record(
                $event->eventId, $event->occurredAt, $company, $domain, $entityType, $entity, $event->eventType,
            ));
        }
    }

    private function remind(ScopeContext $scope, EventEnvelope $event): void
    {
        $post = $this->uuid($event->payload['entity_id'] ?? null);
        $this->uuid($event->payload['wakeup_id'] ?? null);
        $count = $event->payload['payload_json']['reminder_count'] ?? null;
        if (!is_int($count) || !isset(AckReminder::HOURS[$count]) || ($event->payload['entity_type'] ?? null) !== 'soc_post'
            || ($event->payload['dedupe_key'] ?? null) !== AckReminder::sourceId($post, $count)) {
            throw new RuntimeException('Invalid acknowledgement reminder wakeup.');
        }
        $limit = min(50, (int) ($this->tariffs->limitFor($scope->accountId, 'soc.fanout_batch_size') ?? '50'));
        if ($limit < 1) {
            throw new RuntimeException('Feed fanout is disabled by the signed tariff.');
        }
        do {
            $processed = $this->transaction->run($scope, function () use ($scope, $post, $count, $limit): int {
                $recipients = $this->targets->applyReminder($post, $count, $limit);
                foreach ($recipients as $recipient) {
                    $this->events->reminderDue($scope, $post, $recipient, $count);
                }

                return count($recipients);
            });
        } while ($processed === $limit);
    }

    private function validOrigin(EventEnvelope $event, string $company): bool
    {
        return match ($event->originScopeType) {
            'company' => $event->originScopeId === $company,
            'department', 'entity' => preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $event->originScopeId) === 1,
            default => false,
        };
    }

    private function uuid(mixed $value): string
    {
        if (!is_string($value) || !Uuid::isValid($value) || strtolower($value) !== $value) {
            throw new RuntimeException('Invalid company feed event resource.');
        }

        return $value;
    }
}
