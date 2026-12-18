<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Modules\Messenger\Application\Ports\RecipientDirectory;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\ResolveDiscussionRepository;

final readonly class MessengerMessages
{
    public function __construct(
        private MessengerTransaction $transactions,
        private ChannelPolicy $policy,
        private ChatGateway $chat,
        private MessageIndex $index,
        private AttachmentRepository $attachments,
        private ResolveDiscussionRepository $discussions,
        private RecipientDirectory $directory,
    ) {}

    /** @return array{items: list<array<string, mixed>>, next_cursor: ?string} */
    public function list(MessengerAccess $access, string $channel, ?string $cursor): array
    {
        return $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $cursor): array {
            $page = $this->chat->messages($access->actorId, $channel, $cursor, $scope['project_id']);
            $attachments = $this->attachments->forMessages($channel, array_column($page['items'], 'id'));
            foreach ($page['items'] as $index => $message) {
                $page['items'][$index]['attachments'] = ($message['deleted'] ?? false) ? [] : ($attachments[$message['id']] ?? []);
                if ($message['sender_id'] !== $access->actorId || ($message['sender_type'] ?? 'user') !== 'user') {
                    unset($page['items'][$index]['client_message_id']);
                }
            }

            return $page;
        });
    }

    /** @return array<string, mixed> */
    public function send(MessengerAccess $access, string $channel, string $body, string $clientId, ?string $replyTo = null): array
    {
        return $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $body, $clientId, $replyTo): array {
            $this->requireAction($scope, 'send');
            $message = $this->chat->send($access->actorId, $channel, $body, $clientId, $replyTo, $scope['project_id']);
            $this->index->record($scope, $message);

            return $message;
        }, write: true);
    }

    public function resolveChannel(MessengerAccess $access, string $channel): array
    {
        return $this->policy->withChannel($access, $channel, function (array $row) use ($access, $channel): array {
            $active = ($row['company_id'] === null || $row['company_id'] === $access->companyId)
                && ($row['visibility_scope'] !== 'holding_dm' || $access->crossCompanyDirectEnabled)
                && !$row['is_frozen'] && !$row['chatom_frozen'] && $row['archived_at'] === null && $row['locked_at'] === null;
            $allowed = $this->chat->allowedActions($row['channel_kind'], $row['channel_role']);
            $writable = $active && ($row['project_writable'] ?? true) && in_array('send', $allowed, true)
                && in_array('messenger.message.post_internal', $access->capabilities, true);
            $capabilities = $writable ? ['read', 'send', 'members'] : ['read', 'members'];
            if (in_array('messenger.channel.search', $access->capabilities, true)) {
                $capabilities[] = 'search';
            }
            if ($active) {
                foreach (['edit' => 'messenger.message.edit', 'delete' => 'messenger.message.delete', 'react' => 'messenger.message.react'] as $action => $permission) {
                    if (!in_array($permission, $access->capabilities, true)
                        || ($row['project_id'] !== null && !in_array($action, $row['project_actions'] ?? [], true))) {
                        continue;
                    }
                    if (in_array($action, $allowed, true) || ($action === 'delete' && in_array('moderate', $allowed, true))) {
                        $capabilities[] = $action === 'react' ? 'reaction_state' : $action;
                        if ($action === 'delete' && in_array('moderate', $allowed, true)) {
                            $capabilities[] = 'moderate';
                        }
                    }
                }
                if ($row['project_id'] === null && $writable && in_array('react', $allowed, true)
                    && in_array('messenger.message.react', $access->capabilities, true)) {
                    $capabilities[] = 'react';
                }
                if ($row['project_id'] === null && $row['company_id'] !== null && in_array('messenger.channel.membership', $access->capabilities, true)
                    && (in_array($row['channel_kind'], ['group_dm', 'team_public', 'team_private'], true)
                        || ($row['channel_kind'] === 'announcement' && $row['channel_role'] === 'owner'))) {
                    foreach (['add' => 'add_member', 'remove' => 'remove_member', 'role' => 'change_member_role'] as $action => $capability) {
                        if (in_array($action, $allowed, true)) {
                            $capabilities[] = $capability;
                        }
                    }
                    if (array_intersect(['add', 'remove', 'role'], $allowed)) {
                        $capabilities[] = 'membership';
                    }
                }
            }

            return [
                'space' => 'messenger', 'channelId' => $channel, 'mode' => $writable ? 'write' : 'readonly',
                'capabilities' => $capabilities,
                'accessEpoch' => (int) $row['acl_version'],
                'lastReadMessageId' => $row['visible_watermark'],
            ];
        }, resolve: true);
    }

    public function ownSendOutcome(MessengerAccess $access, string $channel, string $clientId): ?array
    {
        return $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $clientId): ?array {
            $result = $this->discussions->ownMessage('messenger', $channel, $access->actorId, $clientId);
            if ($result !== null && (int) $result['position'] <= (int) $scope['history_floor']) {
                return null;
            }
            if ($result !== null) {
                $result = $this->chat->message($access->actorId, $channel, $result['id'], $scope['project_id']);
                $result['attachments'] = $this->attachments->forMessages($channel, [$result['id']])[$result['id']] ?? [];
            }

            return $result;
        });
    }

    /** @param list<string> $options @return array<string, mixed> */
    public function poll(MessengerAccess $access, string $channel, string $question, array $options, string $clientId): array
    {
        return $this->transactions->run($access->scope, function () use ($access, $channel, $question, $options, $clientId): array {
            $scope = $this->policy->authorize($access, $channel, write: true);
            $message = $this->chat->createPoll($access->actorId, $channel, $question, $options, $clientId);
            $this->index->record($scope, $message);

            return $message;
        });
    }

    public function react(MessengerAccess $access, string $message, string $emoji): void
    {
        $channel = $this->transactions->run($access->scope, fn () => $this->index->findChannel($message));
        if ($channel === null) {
            throw self::denied();
        }
        $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $message, $emoji): void {
            $this->requireAction($scope, 'react');
            $this->chat->setReaction($access->actorId, $channel, $message, $emoji, true, $scope['project_id']);
        }, action: 'react');
    }

    public function search(MessengerAccess $access, string $channel, string $query, ?string $cursor): array
    {
        $access->require('messenger.channel.read');
        $access->require('messenger.channel.search');
        return $this->policy->withChannel($access, $channel, fn (array $scope): array =>
            $this->chat->search($access->actorId, $channel, $query, $cursor, $scope['project_id']));
    }

    public function edit(MessengerAccess $access, string $channel, string $message, string $body, int $revision): array
    {
        return $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $message, $body, $revision): array {
            $this->requireAction($scope, 'edit');
            $result = $this->chat->edit($access->actorId, $channel, $message, $body, $revision, $scope['project_id']);
            $this->index->replace('messenger', $channel, $message, $body);
            $result['attachments'] = $this->attachments->forMessages($channel, [$message])[$message] ?? [];
            return $result;
        }, action: 'edit');
    }

    public function remove(MessengerAccess $access, string $channel, string $message, int $revision): void
    {
        $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $message, $revision): void {
            $row = $this->chat->message($access->actorId, $channel, $message, $scope['project_id']);
            $own = $row['sender_type'] === 'user' && $row['sender_id'] === $access->actorId;
            $allowed = $this->chat->allowedActions($scope['channel_kind'], $scope['channel_role']);
            if (!in_array('moderate', $allowed, true) && (!$own || !in_array('delete', $allowed, true))) {
                throw self::denied();
            }
            $this->chat->remove($access->actorId, $channel, $message, $revision, $scope['project_id']);
            $this->index->replace('messenger', $channel, $message, null);
        }, action: 'delete');
    }

    public function setReaction(MessengerAccess $access, string $channel, string $message, string $emoji, bool $present, string $operationId): array
    {
        return $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $message, $emoji, $present, $operationId): array {
            $this->requireAction($scope, 'react');
            // Recheck target visibility, including the durable history floor, before any replay.
            $current = $this->chat->message($access->actorId, $channel, $message, $scope['project_id']);
            if ($this->index->reserveReaction($access, 'messenger', $channel, $message, $emoji, $present, $operationId)) {
                $current = $this->chat->setReaction($access->actorId, $channel, $message, $emoji, $present, $scope['project_id']);
            }
            $current['attachments'] = $this->attachments->forMessages($channel, [$message])[$message] ?? [];
            return $current;
        }, action: 'react');
    }

    public function members(MessengerAccess $access, string $channel): array
    {
        $access->require('messenger.channel.read');
        return $this->policy->withChannel($access, $channel, fn (array $scope): array =>
            $this->chat->members($access->actorId, $channel, $scope['project_id']));
    }

    public function membership(MessengerAccess $access, string $channel, string $member, ?string $role, bool $historyVisible): void
    {
        $access->require('messenger.channel.read');
        $access->require('messenger.channel.membership');
        if ($role !== null && !in_array($access->companyId, $this->directory->companies($access, $member), true)) {
            throw self::denied();
        }
        $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $member, $role, $historyVisible): void {
            $this->chat->membership($access->actorId, $channel, $member, $role, $historyVisible, $scope['project_id']);
        }, action: 'membership', member: ['targetActorId' => $member, 'targetRole' => $role]);
    }

    private function requireAction(array $scope, string $action): void
    {
        if (!in_array($action, $this->chat->allowedActions($scope['channel_kind'], $scope['channel_role']), true)) {
            throw self::denied();
        }
    }

    private static function denied(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
    }

    public function markRead(MessengerAccess $access, string $channel, string $message): void
    {
        $this->policy->withChannel($access, $channel, function (array $scope) use ($access, $channel, $message): void {
            $this->index->markRead($channel, $access->actorId, $message, $scope['project_id']);
        });
    }
}
