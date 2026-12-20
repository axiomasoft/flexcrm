<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use Closure;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Application\Services\MessengerAttachments;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class ReadEntityAttachmentQuery
{
    public function __construct(private EntityDiscussionMessages $messages, private MessengerAttachments $attachments) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, EntityReference $entity, string $message, string $id,
        ?string $cap, ?string $channel, bool $company): array
    {
        return $this->attachments->readReference($access, $id, $message, fn (Closure $work) =>
            $this->messages->attachmentGate($access, $entity, $cap, $channel, $company, false, $work), true);
    }
}
