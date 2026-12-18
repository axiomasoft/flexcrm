<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Chatom\ChatomGateway;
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
    ) {}

    /** @return array{items: list<array<string, mixed>>, next_cursor: ?string} */
    public function list(MessengerAccess $access, string $channel, ?string $cursor): array
    {
        return $this->transactions->run($access->scope, function () use ($access, $channel, $cursor): array {
            $this->policy->authorize($access, $channel);

            $page = $this->chat->messages($access->actorId, $channel, $cursor);
            $attachments = $this->attachments->forMessages($channel, array_column($page['items'], 'id'));
            foreach ($page['items'] as $index => $message) {
                $page['items'][$index]['attachments'] = $attachments[$message['id']] ?? [];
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
        return $this->transactions->run($access->scope, function () use ($access, $channel, $body, $clientId, $replyTo): array {
            $scope = $this->policy->authorize($access, $channel, write: true);
            if ($replyTo !== null && !$this->chat instanceof ChatomGateway) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.reply_unavailable', 'Message reply unavailable.');
            }
            $message = $replyTo === null
                ? $this->chat->send($access->actorId, $channel, $body, $clientId)
                : $this->chat->send($access->actorId, $channel, $body, $clientId, $replyTo);
            $this->index->record($scope, $message);

            return $message;
        });
    }

    public function resolveChannel(MessengerAccess $access, string $channel): array
    {
        return $this->transactions->run($access->scope, function () use ($access, $channel): array {
            $row = $this->policy->authorize($access, $channel);
            $writable = ($row['company_id'] === null || $row['company_id'] === $access->companyId)
                && ($row['visibility_scope'] !== 'holding_dm' || $access->crossCompanyDirectEnabled)
                && !$row['is_frozen'] && ($row['archived_at'] ?? null) === null && ($row['locked_at'] ?? null) === null
                && in_array('messenger.message.post_internal', $access->capabilities, true);
            $capabilities = $writable ? ['read', 'send'] : ['read'];
            if ($writable && in_array('messenger.message.react', $access->capabilities, true)) {
                $capabilities[] = 'react';
            }

            return [
                'space' => 'messenger', 'channelId' => $channel, 'mode' => $writable ? 'write' : 'readonly',
                'capabilities' => $capabilities,
                'accessEpoch' => (int) $row['acl_version'],
                'lastReadMessageId' => $this->discussions->ordinaryWatermark($channel, $access->actorId),
            ];
        });
    }

    public function ownSendOutcome(MessengerAccess $access, string $channel, string $clientId): ?array
    {
        return $this->transactions->run($access->scope, function () use ($access, $channel, $clientId): ?array {
            $this->policy->authorize($access, $channel);
            $result = $this->discussions->ownMessage('messenger', $channel, $access->actorId, $clientId);
            if ($result !== null) {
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
        $this->transactions->run($access->scope, function () use ($access, $message, $emoji): void {
            $channel = $this->index->findChannel($message);
            if ($channel === null) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Message channel access denied.');
            }

            $this->policy->authorize($access, $channel, write: true);
            $this->chat->react($access->actorId, $message, $emoji);
        });
    }

    public function markRead(MessengerAccess $access, string $channel, string $message): void
    {
        $this->transactions->run($access->scope, function () use ($access, $channel, $message): void {
            $this->policy->authorize($access, $channel);
            $this->index->markRead($channel, $access->actorId, $message);
        });
    }
}
