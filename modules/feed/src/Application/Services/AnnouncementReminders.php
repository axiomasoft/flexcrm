<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Application\Ports\ReminderWakeupPort;
use FlexCrm\Modules\Feed\Domain\AckReminder;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class AnnouncementReminders
{
    public function __construct(
        private FeedTransaction $transaction,
        private AnnouncementTargets $targets,
        private ReminderWakeupPort $wakeup,
        private FeedEntitlements $entitlements,
    ) {}

    public function dispatch(FeedAccess $access, string $postId): bool
    {
        $access->require('soc.post.publish_company');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        $actor = $access->scope->actorId;
        $schedule = $this->transaction->run($access->scope, fn (): array => $this->targets->reminderSchedule($postId, $actor));
        $published = (new DateTimeImmutable($schedule['published_at']))->setTimezone(new \DateTimeZone('UTC'));
        $complete = true;
        foreach (AckReminder::HOURS as $count => $hours) {
            if (($schedule['scheduled_mask'] & (1 << ($count - 1))) !== 0) {
                continue;
            }
            if ($this->wakeup->schedule($access, $postId, $count, $schedule['operation_ids'][$count - 1], $published->modify("+{$hours} hours"))) {
                $this->transaction->run($access->scope, fn () => $this->targets->markScheduled($postId, $count, $actor));
            } else {
                $complete = false;
            }
        }

        return $complete;
    }
}
