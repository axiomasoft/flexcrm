<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\{AddMember, ChangeMemberRole, FindMember, ListMembers, RemoveMember};
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Data\{DeleteMessage, EditMessage, FindMessages};
use Chatom\Messages\Enums\{DeleteScope, MessageType};
use Chatom\Reactions\Data\RemoveReaction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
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
        private Members $memberApi,
        private ChannelTypeRegistry $types,
        private SpaceDefinitions $spaces,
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

        $floor = $this->historyFloor($actorId, $channelId);
        $visible = array_values(array_filter($page->items, static fn (MessageView $item): bool => $item->position > $floor));
        return ['items' => array_map(fn (MessageView $item) => $this->actorProjection($item, $actorId, [$channelId => $floor]), $visible),
            'next_cursor' => count($visible) < count($page->items) ? null : $page->nextCursor];
    }

    public function send(string $actorId, string $channelId, string $body, string $clientMessageId, ?string $replyTo = null, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channelId, $projectId);
        if ($replyTo !== null) {
            $this->target($actorId, $channelId, $replyTo);
            $target = $this->database?->connection('pgsql')->table('messenger.chatom_msg_messages')
                ->where('id', $replyTo)->where('channel_id', $channelId)->whereNull('deleted_at')
                ->whereIn('status', ['sent', 'delivered', 'read'])->lock('FOR SHARE')->first(['id']);
            if ($target === null || $this->messagesApi->find(new FindMessage(MessageId::from($replyTo), includeContributions: false))->channel->value !== $channelId) {
                throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
            }
        }

        $existing = $this->database->connection('pgsql')->table('messenger.chatom_msg_messages')->where(['channel_id' => $channelId,
            'sender_type' => 'user', 'sender_id' => $actorId, 'client_message_id' => $clientMessageId])->value('position');
        if ($existing !== null && $existing <= $this->historyFloor($actorId, $channelId)) {
            throw self::missing();
        }
        return $this->sendDocument($actorId, $channelId, MessageDocument::fromPlainText($body), $clientMessageId, $replyTo);
    }

    public function react(string $actorId, string $messageId, string $emoji): void
    {
        $channel = $this->database?->connection('pgsql')->table('messenger.chatom_msg_messages')
            ->where('id', $messageId)->value('channel_id');
        $this->assertBinding($actorId, $channel, null);
        $this->target($actorId, $channel, $messageId);
        $this->vendorMutation(fn () => $this->reactions->add(new AddReaction(MessageId::from($messageId), $this->actor($actorId), $emoji)), message: true);
    }

    public function allowedActions(string $kind, string $role): array
    {
        $member = MemberRole::tryFrom($role);
        if ($member === null || !$this->types->has($kind)) {
            return [];
        }
        $type = $this->types->get($kind);
        $actions = [];
        foreach ([
            'send' => ChannelAction::SendMessage, 'edit' => ChannelAction::EditOwnMessage,
            'delete' => ChannelAction::DeleteOwnMessage, 'moderate' => ChannelAction::DeleteAnyMessage,
            'react' => ChannelAction::AddReaction, 'add' => ChannelAction::AddMembers,
            'remove' => ChannelAction::RemoveMembers, 'role' => ChannelAction::UpdateChannel,
        ] as $name => $action) {
            if ($type->allows($member, $action)) {
                $actions[] = $name;
            }
        }
        return $actions;
    }

    public function search(string $actorId, string $channel, string $query, ?string $cursor, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channel, $projectId);
        $floor = $this->historyFloor($actorId, $channel);
        $rows = $this->database->connection('pgsql')->table('messenger.chatom_msg_messages')
            ->where('channel_id', $channel)->where('position', '>', $floor)
            ->whereNull('deleted_at')->whereIn('status', ['sent', 'delivered', 'read'])
            ->whereRaw('pg_catalog.strpos(pg_catalog.lower(body), pg_catalog.lower(?)) > 0', [$query]);
        if ($cursor !== null) {
            $position = filter_var($cursor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($position === false) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid search cursor.');
            }
            $rows->where('position', '<', $position);
        }
        $page = $rows->orderByDesc('position')->limit(51)->get(['id', 'position'])->all();
        $items = array_slice($page, 0, 50);
        $views = $this->messagesApi->findMany(new FindMessages(array_map(static fn ($row) => MessageId::from($row->id), $items), includeContributions: false));
        return ['items' => array_map(fn (MessageView $view) => $this->actorProjection($view, $actorId, [$channel => $floor]), $views),
            'next_cursor' => count($page) > 50 ? (string) $items[49]->position : null];
    }

    public function message(string $actorId, string $channel, string $message, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channel, $projectId);
        $this->target($actorId, $channel, $message);
        return $this->actorProjection($this->messagesApi->find(new FindMessage(MessageId::from($message), includeContributions: false)), $actorId);
    }

    public function edit(string $actorId, string $channel, string $message, string $body, int $revision, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channel, $projectId);
        $target = $this->target($actorId, $channel, $message, lock: true, allowDeleted: true);
        if ($target->sender_id !== $actorId || $target->sender_type !== 'user' || $target->type !== 'regular') {
            throw self::denied();
        }
        $this->assertRevision($target, $revision);
        $view = $this->vendorMutation(fn () => $this->messagesApi->edit(new EditMessage(MessageId::from($message),
            $this->actor($actorId), MessageDocument::fromPlainText($body), $revision)), message: true);
        return $this->actorProjection($view, $actorId);
    }

    public function remove(string $actorId, string $channel, string $message, int $revision, ?string $projectId = null): void
    {
        $this->assertBinding($actorId, $channel, $projectId);
        $target = $this->target($actorId, $channel, $message, lock: true);
        if ($target->type !== 'regular') {
            throw self::denied();
        }
        $this->assertRevision($target, $revision);
        $this->vendorMutation(fn () => $this->messagesApi->delete(new DeleteMessage(MessageId::from($message), $this->actor($actorId),
            DeleteScope::Everyone, $revision)), message: true);
    }

    public function setReaction(string $actorId, string $channel, string $message, string $emoji, bool $present, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channel, $projectId);
        $this->target($actorId, $channel, $message, lock: true);
        $this->vendorMutation(function () use ($actorId, $message, $emoji, $present): void {
            if ($present) {
                $this->reactions->add(new AddReaction(MessageId::from($message), $this->actor($actorId), $emoji));
            } else {
                $this->reactions->remove(new RemoveReaction(MessageId::from($message), $this->actor($actorId), $emoji));
            }
        }, message: true);
        return $this->message($actorId, $channel, $message, $projectId);
    }

    public function members(string $actorId, string $channel, ?string $projectId = null): array
    {
        $this->assertBinding($actorId, $channel, $projectId);
        $cursor = null;
        $items = [];
        do {
            $page = $this->memberApi->list(new ListMembers(ChannelId::from($channel), cursor: $cursor));
            $users = [];
            foreach ($page->items as $member) {
                if ($member->actor->type === 'user') {
                    $users[$member->actor->id] = $member->role === MemberRole::Member ? 'participant' : $member->role->value;
                }
            }
            if ($users !== []) {
                $visibility = $this->database->connection('pgsql')->table('messenger.msg_channel_history_floors')
                    ->where('channel_id', $channel)->whereIn('user_id', array_keys($users))->pluck('history_visible', 'user_id');
                foreach ($users as $user => $role) {
                    $items[] = ['user_id' => $user, 'role' => $role, 'history_visible' => $visibility[$user] ?? true];
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        return $items;
    }

    public function membership(string $actorId, string $channel, string $target, ?string $role, bool $historyVisible, ?string $projectId = null): void
    {
        $this->assertBinding($actorId, $channel, $projectId);
        $db = $this->database->connection('pgsql');
        $scope = $db->table('messenger.channel_scopes as scope')->join('messenger.chatom_msg_channels as channel', 'channel.id', '=', 'scope.chatom_channel_id')
            ->where('scope.chatom_channel_id', $channel)->lockForUpdate()->first(['scope.company_id', 'scope.channel_kind', 'scope.acl_version', 'channel.next_message_position']);
        if ($scope === null || $scope->company_id === null || !in_array($scope->channel_kind, ['group_dm', 'team_public', 'team_private', 'announcement'], true)) {
            throw self::denied();
        }
        $id = ChannelId::from($channel);
        $caller = $this->memberApi->find(new FindMember($id, $this->actor($actorId)));
        $member = $this->memberApi->find(new FindMember($id, $this->actor($target)));
        if ($caller === null || $member?->role === MemberRole::Owner || $member?->role === MemberRole::Guest || $actorId === $target
            || ($scope->channel_kind === 'announcement' && $caller->role !== MemberRole::Owner)
            || ($caller->role !== MemberRole::Owner && ($role === 'moderator' || $member?->role === MemberRole::Moderator))) {
            throw self::denied();
        }
        $actions = $this->allowedActions($scope->channel_kind, $caller->role->value);
        if ($role === null) {
            if (!in_array('remove', $actions, true)) {
                throw self::denied();
            }
            if ($member === null) { return; }
            $this->vendorMutation(fn () => $this->memberApi->remove(new RemoveMember($id, $this->actor($target), $this->actor($actorId))));
        } else {
            $desired = $role === 'moderator' ? MemberRole::Moderator : MemberRole::Member;
            if ($member === null) {
                if (!in_array('add', $actions, true)) { throw self::denied(); }
                $rejoining = $db->table('messenger.chatom_msg_members')->where('channel_id', $channel)
                    ->where('actor_type', 'user')->where('actor_id', $target)->whereNotNull('left_at')->exists();
                // A rejoin closes all pre-admission history, including messages by that former member.
                $historyVisible = $historyVisible && !$rejoining;
                if (!$historyVisible && $this->spaces->get(SpaceId::from('default'))->driverOverride('broadcast') !== 'null') {
                    throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.history_admission_unavailable', 'History admission is unavailable.');
                }
                $this->vendorMutation(fn () => $this->memberApi->add(new AddMember($id, $this->actor($target), $desired, $this->actor($actorId))));
                $floor = $historyVisible ? 0 : (int) $scope->next_message_position;
                $db->table('messenger.msg_channel_history_floors')->upsert([[
                    'company_id' => $scope->company_id, 'channel_id' => $channel, 'user_id' => $target,
                    'history_floor' => $floor, 'history_visible' => $historyVisible,
                ]], ['channel_id', 'user_id'], ['history_floor', 'history_visible']);
            } elseif ($member->role !== $desired) {
                if (!in_array('role', $actions, true)) { throw self::denied(); }
                $this->vendorMutation(fn () => $this->memberApi->changeRole(new ChangeMemberRole($id, $this->actor($target), $desired,
                    $member->revision, $this->actor($actorId))));
            } else {
                return;
            }
        }
        $db->table('messenger.channel_scopes')->where('chatom_channel_id', $channel)->update(['acl_version' => $scope->acl_version + 1]);
    }

    private function historyFloor(string $actorId, string $channel): int
    {
        return (int) $this->database->connection('pgsql')->table('messenger.msg_channel_history_floors')
            ->where(['channel_id' => $channel, 'user_id' => $actorId])->value('history_floor');
    }

    private function target(string $actorId, string $channel, string $message, bool $lock = false, bool $allowDeleted = false): object
    {
        $query = $this->database->connection('pgsql')->table('messenger.chatom_msg_messages')
            ->where(['id' => $message, 'channel_id' => $channel])->where('position', '>', $this->historyFloor($actorId, $channel))
            ->whereIn('status', ['sent', 'delivered', 'read']);
        if ($lock) {
            $query->lockForUpdate();
        }
        if (!$allowDeleted) {
            $query->whereNull('deleted_at');
        }
        return $query->first(['sender_id', 'sender_type', 'type', 'revision', 'deleted_at']) ?? throw self::missing();
    }

    private function assertRevision(object $target, int $expected): void
    {
        if ((int) $target->revision !== $expected || $target->deleted_at !== null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.message_revision_conflict', 'Message revision conflict.');
        }
    }

    /** @param array<string, int> $floors Visibility floors from the current actor's page. */
    private function actorProjection(MessageView $message, string $actor, array $floors = []): array
    {
        $row = $this->project($message);
        if ($row['reply_to_id'] !== null && !$this->database->connection('pgsql')->table('messenger.chatom_msg_messages')
            ->where(['id' => $row['reply_to_id'], 'channel_id' => $row['channel_id']])
            ->where('position', '>', $floors[$row['channel_id']] ?? $this->historyFloor($actor, $row['channel_id']))
            ->whereIn('status', ['sent', 'delivered', 'read'])->exists()) {
            $row['reply_to_id'] = null;
        }
        $row['own_reactions'] = ($row['deleted'] ?? false) ? [] : $this->database->connection('pgsql')->table('messenger.chatom_msg_reactions')
            ->where(['message_id' => $message->id->value, 'actor_type' => 'user', 'actor_id' => $actor])->pluck('emoji')->all();
        if ($row['sender_type'] !== 'user' || $row['sender_id'] !== $actor) {
            unset($row['client_message_id']);
        }
        return $row;
    }

    private static function denied(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
    }

    private static function missing(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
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
            'client_message_id' => $message->type === MessageType::Deleted ? null : $message->clientMessageId,
            'reaction_summary' => $message->type === MessageType::Deleted ? null : $message->reactionSummary,
            'body' => $message->type === MessageType::Deleted ? '' : $message->body,
            'revision' => $message->revision,
            'edited_at' => $message->editedAt?->format(DATE_ATOM),
            'deleted' => $message->type === MessageType::Deleted,
            'position' => $message->position,
            'poll' => $poll,
            'created_at' => $message->createdAt->format(DATE_ATOM),
        ];
    }
}
