<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\AiBridge;

use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use InvalidArgumentException;

final readonly class WriteAgentReplySlot
{
    public const TOOL = 'comms.write_agent_reply_slot';

    public function __construct(private AgentReplySlot $slots) {}

    /** Frozen MCP tool input is plain text. Rich replies use the same preallocated slot. */
    public function execute(string $slotId, #[\SensitiveParameter] string $body): MessageId
    {
        if (trim($body) === '' || strlen($body) > 8192 || !mb_check_encoding($body, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid agent reply body.');
        }

        return $this->commit($slotId, MessageDocument::fromPlainText($body));
    }

    public function commit(string $slotId, MessageDocument $content): MessageId
    {
        if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $slotId)) {
            throw new InvalidArgumentException('Invalid agent reply slot.');
        }

        return $this->slots->commit($slotId, $content,
            static fn (DurableAgentReply $reply, string $slot): MessageId => $reply->send($slot, $content));
    }
}
