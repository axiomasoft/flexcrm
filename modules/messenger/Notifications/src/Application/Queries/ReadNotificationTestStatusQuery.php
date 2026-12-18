<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Queries;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;

final readonly class ReadNotificationTestStatusQuery
{
    public function __construct(private Notifications $notifications) {}

    public function handle(MessengerAccess $access, string $id): ?array
    {
        $access->require('notifications.preferences.manage');
        $state = $this->notifications->testStatus($access->scope, NotificationInput::uuid($id));

        return $state === null ? null : ['state' => $state];
    }
}
