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
use Chatom\Messages\Data\{FindMessage, MessageHistory};
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Data\AddReaction;
use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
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
        return $this->vendorMutation(
            fn (): string => $this->channels->openDirect(new OpenDirectChannel($this->actor($actorId), $this->actor($recipientId)))->id->value,
        );
    }

    /** @param list<string> $members */
    public function createChannel(string $actorId, string $kind, string $title, array $members = [], ?string $projectId = null): string
    {
        return $this->vendorMutation(
            fn (): string => $this->channels->create(new CreateChannel(
                $kind, $this->actor($actorId), title: $title, members: array_map($this->actor(...), $members),
                extraData: $projectId === null ? [] : ['project_id' => $projectId],
            ))->id->value,
        );
    }

    public function messages(string $actorId, string $channelId, ?string $cursor, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channelId, $projectId);
        $page = $this->messagesApi->history(new MessageHistory(ChannelId::from($channelId), cursor: $cursor));

        return ['items' => array_map($this->project(...), $page->items), 'next_cursor' => $page->nextCursor];
    }

    public function send(string $actorId, string $channelId, string $body, string $clientMessageId, ?string $replyTo = null, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channelId, $projectId);
        if ($replyTo !== null) {
            $target = $this->database?->connection('pgsql')->table('messenger.chatom_msg_messages')
                ->where('id', $replyTo)->where('channel_id', $channelId)->whereNull('deleted_at')
                ->whereIn('status', ['sent', 'delivered', 'read'])->lock('FOR SHARE')->first(['id']);
            if ($target === null || $this->messagesApi->find(new FindMessage(MessageId::from($replyTo), includeContributions: false))->channel->value !== $channelId) {
                throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
            }
        }

        return $this->sendDocument($actorId, $channelId, MessageDocument::fromPlainText($body), $clientMessageId, $replyTo);
    }

    public function react(string $actorId, string $messageId, string $emoji): void
    {
        $channel = $this->database?->connection('pgsql')->table('messenger.chatom_msg_messages')
            ->where('id', $messageId)->value('channel_id');
        $this->assertBinding($actorId, $channel, null);
        $this->vendorMutation(fn () => $this->reactions->add(new AddReaction(MessageId::from($messageId), $this->actor($actorId), $emoji)), message: true);
    }

    public function createPoll(string $actorId, string $channelId, string $question, array $options, string $clientMessageId): array
    {
        $this->assertBinding($actorId, $channelId, null);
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
        $this->assertBinding($actorId, $channelId, null);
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
        $sent = $this->vendorMutation($send, message: true);

        return $this->project($sent->message) + ['blocks' => $blocks];
    }

    /** Legacy SDK callers have no project proof and must never reach project history or mutations. */
    private function assertBinding(string $actorId, ?string $channelId, ?string $projectId): void
    {
        $db = $this->database?->connection('pgsql');
        if (!$channelId || !$db || !$db->transactionLevel()
            || !$db->table('messenger.channel_scopes as scope')
                ->join('messenger.chatom_msg_channels as channel', 'channel.id', '=', 'scope.chatom_channel_id')
                ->join('messenger.chatom_msg_members as member', 'member.channel_id', '=', 'channel.id')
                ->where(['scope.chatom_channel_id' => $channelId, 'scope.project_id' => $projectId,
                    'member.actor_id' => $actorId, 'member.actor_type' => 'user'])
                ->whereRaw("channel.extra_data->>'project_id' IS NOT DISTINCT FROM scope.project_id::text")
                ->whereNull('channel.deleted_at')->whereNull('member.left_at')->exists()) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }
    }

    private function sendDocument(string $actorId, string $channelId, MessageDocument $document, string $clientMessageId, ?string $replyTo = null): array
    {
        $sent = $this->vendorMutation(fn () => $this->messagesApi->send(new SendMessage(
            ChannelId::from($channelId), $this->actor($actorId), $document, clientMessageId: $clientMessageId,
            replyTo: $replyTo === null ? null : MessageId::from($replyTo),
        )), message: true);

        return $this->project($sent->message);
    }

    /** @template T @param Closure(): T $operation @return T */
    private function vendorMutation(Closure $operation, bool $message = false): mixed
    {
        if ($this->stateGuard === null || $this->database === null) {
            return $operation();
        }

        $tables = ['chatom_msg_outbox', 'chatom_msg_outbox_deliveries'];
        if ($message) {
            $tables[] = 'chatom_msg_messages';
            $tables[] = 'chatom_msg_receipts';
        }
        $qualified = array_map(static fn (string $table): string => 'messenger.'.$table, $tables);

        return $this->stateGuard->runGuarded(
            $message ? 'messenger.chatom_message' : 'messenger.chatom_channel',
            [...$tables, ...$qualified],
            $operation,
            $this->database->connection('pgsql'),
        );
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
            'sender_type' => $message->sender->type,
            'reply_to_id' => $message->replyTo?->value,
            'client_message_id' => $message->clientMessageId,
            'reaction_summary' => $message->reactionSummary,
            'body' => $message->body,
            'position' => $message->position,
            'poll' => $poll,
            'created_at' => $message->createdAt->format(DATE_ATOM),
        ];
    }
}
