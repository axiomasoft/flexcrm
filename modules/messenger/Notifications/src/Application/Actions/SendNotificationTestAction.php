<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use InvalidArgumentException;

final readonly class SendNotificationTestAction
{
    public function __construct(private Notifications $notifications, private NotificationDeliveryPolicy $policy) {}

    public function handle(MessengerAccess $access, array $input, string $key, string $hash): array
    {
        $access->require('notifications.preferences.manage');
        $category = NotificationInput::category($input['category'] ?? null);
        $channel = $input['channel'] ?? null;
        if (str_starts_with($category, 'sub_') || !is_string($channel) || !$this->policy->available($channel) || ($input['fixtureId'] ?? null) !== 'test-notice'
            || array_diff(array_keys($input), ['category', 'channel', 'fixtureId'])) {
            throw new InvalidArgumentException('Only a synthetic test notification on an available channel is permitted.');
        }
        $id = $this->notifications->sendTest($access->scope, $channel, $key, $hash);

        // POST replays the original acceptance receipt. GET reports current delivery status.
        return ['operationId' => $id, 'state' => 'queued'];
    }
}
