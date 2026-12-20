<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use Closure;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Application\Services\MessengerAttachments;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class BindEntityAttachmentAction
{
    public function __construct(private EntityDiscussionMessages $messages, private MessengerAttachments $attachments) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, EntityReference $entity, string $message, array $input,
        ?string $cap, ?string $channel, bool $company): string
    {
        return $this->attachments->bindReference($access, $message, $input, fn (Closure $work) =>
            $this->messages->attachmentGate($access, $entity, $cap, $channel, $company, true, $work), true);
    }
}
