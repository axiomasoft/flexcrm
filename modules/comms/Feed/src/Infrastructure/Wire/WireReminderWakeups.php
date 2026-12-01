<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Feed\Application\Ports\ReminderWakeupPort;
use FlexCrm\Modules\Feed\Domain\AckReminder;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Ramsey\Uuid\Uuid;

final readonly class WireReminderWakeups implements ReminderWakeupPort
{
    public function __construct(private FeedWireClient $wire) {}

    public function schedule(FeedAccess $access, string $postId, int $count, string $operationId, DateTimeImmutable $dueAt): bool
    {
        $id = AckReminder::sourceId($postId, $count);
        try {
            $result = $this->wire->call($access, 'crm',
                new WireOperation('crm.tasks.schedule_wakeup', 'POST', '/internal/v1/tasks/wakeups/schedule'),
                $operationId, $id, [
                    'wakeup_type' => AckReminder::TYPE,
                    'dedupe_key' => $id,
                    'entity_type' => 'soc_post',
                    'entity_id' => $postId,
                    'due_at' => $dueAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                    'payload_json' => ['reminder_count' => $count],
                ]);
        } catch (\RuntimeException | \InvalidArgumentException) {
            return false;
        }
        $wakeId = $result->data->wakeup_id ?? null;

        return $result->outcome === WireOutcome::Applied && is_string($wakeId) && Uuid::isValid($wakeId);
    }
}
