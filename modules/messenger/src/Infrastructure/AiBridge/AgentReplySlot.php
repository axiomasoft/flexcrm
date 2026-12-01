<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\AiBridge;

use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;

interface AgentReplySlot
{
    /**
     * Resolve the signed caller, slot UUID and invocation under the owning Chatom scope.
     * Fence against current audience, reply dependencies and selected bytes at send time.
     * The callback must execute in that scope using Chatom's transactional reply.
     *
     * @param \Closure(DurableAgentReply, string): MessageId $write
     */
    public function commit(string $slotId, MessageDocument $content, \Closure $write): MessageId;
}
