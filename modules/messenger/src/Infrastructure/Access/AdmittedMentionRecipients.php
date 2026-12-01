<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Access;

use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionRecipientDirectory;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\ResolveMentionRecipient;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Events\Dispatcher;

final readonly class AdmittedMentionRecipients implements MentionRecipientDirectory
{
    public function __construct(private Dispatcher $events) {}

    public function accessFor(MessengerAccess $author, string $recipient): ?MessengerAccess
    {
        $access = $this->events->until(new ResolveMentionRecipient($author, $recipient));

        return $access instanceof MessengerAccess && $access->wireClaims !== null && $access->actorId === $recipient
            && $access->scope->accountId === $author->scope->accountId && $access->companyId === $author->companyId
            && $access->scope->incarnation === $author->scope->incarnation ? $access : null;
    }
}
