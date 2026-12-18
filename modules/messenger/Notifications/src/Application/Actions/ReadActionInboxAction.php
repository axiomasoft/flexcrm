<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Dtos\ReadActionInboxInput;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Services\NotificationSubjectResolver;

final readonly class ReadActionInboxAction
{
    public function __construct(private Notifications $notifications, private NotificationSubjectResolver $subjects) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, ReadActionInboxInput $input): array
    {
        $page = $this->notifications->inboxPage($access->scope, $input);

        // Owner I/O runs after the notification read transaction commits.
        return $this->subjects->project($access, $page['items']) + [
            'next_cursor' => $page['next_cursor'],
            'unread_count' => $page['unread_count'],
        ];
    }

    #[\NoDiscard]
    public function open(MessengerAccess $access, string $id): ?array
    {
        $row = $this->notifications->inboxEntry($access->scope, $id);

        return $row === null ? null : $this->subjects->project($access, [$row])['items'][0];
    }
}
