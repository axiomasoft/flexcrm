<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\OpenDirectChannel;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Data\AddReaction;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use Illuminate\Database\DatabaseManager;

final readonly class ChatomGateway implements ChatGateway
{
    public function __construct(
        private Channels $channels,
        private Messages $messagesApi,
        private Reactions $reactions,
        private ?StateMachineSqlGuard $stateGuard = null,
        private ?DatabaseManager $database = null,
    ) {}

    public function openDirect(string $actorId, string $recipientId): string
    {
        return $this->channels->openDirect(new OpenDirectChannel($this->actor($actorId), $this->actor($recipientId)))->id->value;
    }

    public function createChannel(string $actorId, string $kind, string $title): string
    {
        return $this->channels->create(new CreateChannel($kind, $this->actor($actorId), title: $title))->id->value;
    }

    public function messages(string $actorId, string $channelId, ?string $cursor): array
    {
        $page = $this->messagesApi->history(new MessageHistory(ChannelId::from($channelId), cursor: $cursor));

        return ['items' => array_map($this->project(...), $page->items), 'next_cursor' => $page->nextCursor];
    }

    public function send(string $actorId, string $channelId, string $body, string $clientMessageId): array
    {
        return $this->sendDocument($actorId, $channelId, MessageDocument::fromPlainText($body), $clientMessageId);
    }

    public function react(string $actorId, string $messageId, string $emoji): void
    {
        $this->reactions->add(new AddReaction(MessageId::from($messageId), $this->actor($actorId), $emoji));
    }

    public function createPoll(string $actorId, string $channelId, string $question, array $options, string $clientMessageId): array
    {
        $choices = [];
        foreach ($options as $index => $label) {
            $choices[] = ['id' => (string) ($index + 1), 'label' => $label];
        }

        $document = new MessageDocument(MessageDocument::SCHEMA_VERSION, [[
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.poll',
                'instanceId' => 'poll',
                'version' => 1,
                'fallbackText' => $question,
                'data' => ['question' => $question, 'options' => $choices, 'allowMultiselect' => false],
            ],
        ]]);

        return $this->sendDocument($actorId, $channelId, $document, $clientMessageId);
    }

    public function sendStructuredBlocks(
        string $actorId,
        string $channelId,
        string $body,
        array $blocks,
        string $clientMessageId,
        ?string $runId = null,
    ): array {
        $extraData = ['blocks' => $blocks];
        if ($runId !== null && $runId !== '') {
            $extraData['run_id'] = $runId;
        }

        $send = fn (): mixed => $this->messagesApi->send(new SendMessage(
            channel: ChannelId::from($channelId),
            sender: $this->actor($actorId),
            content: MessageDocument::fromPlainText($body),
            clientMessageId: $clientMessageId,
            extraData: $extraData,
        ));
        $sent = $this->stateGuard !== null && $this->database !== null
            ? $this->stateGuard->runGuarded(
                'messenger.chatom_message',
                [
                    'chatom_msg_messages',
                    'chatom_msg_receipts',
                    'chatom_msg_outbox',
                    'messenger.chatom_msg_messages',
                    'messenger.chatom_msg_receipts',
                    'messenger.chatom_msg_outbox',
                ],
                static fn (): mixed => $send(),
                $this->database->connection('pgsql'),
            )
            : $send();

        return $this->project($sent->message) + ['blocks' => $blocks];
    }

    private function sendDocument(string $actorId, string $channelId, MessageDocument $document, string $clientMessageId): array
    {
        $sent = $this->messagesApi->send(new SendMessage(
            ChannelId::from($channelId), $this->actor($actorId), $document, clientMessageId: $clientMessageId,
        ));

        return $this->project($sent->message);
    }

    private function actor(string $id): ActorRef
    {
        return ActorRef::of('user', $id);
    }

    /** @return array<string, mixed> */
    private function project(MessageView $message): array
    {
        $poll = null;
        foreach ($message->content->extensionNodes() as $node) {
            if (($node['ext'] ?? null) === 'chatom.poll') {
                $poll = $node['data'] ?? null;
                break;
            }
        }

        return [
            'id' => $message->id->value,
            'channel_id' => $message->channel->value,
            'sender_id' => $message->sender->id,
            'body' => $message->body,
            'position' => $message->position,
            'poll' => $poll,
            'created_at' => $message->createdAt->format(DATE_ATOM),
        ];
    }
}
