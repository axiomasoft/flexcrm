<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class MessengerMessages
{
    public function __construct(
        private MessengerTransaction $transactions,
        private ChannelPolicy $policy,
        private ChatGateway $chat,
        private MessageIndex $index,
        private AttachmentRepository $attachments,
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
            }

            return $page;
        });
    }

    /** @return array<string, mixed> */
    public function send(MessengerAccess $access, string $channel, string $body, string $clientId): array
    {
        return $this->transactions->run($access->scope, function () use ($access, $channel, $body, $clientId): array {
            $scope = $this->policy->authorize($access, $channel, write: true);
            $message = $this->chat->send($access->actorId, $channel, $body, $clientId);
            $this->index->record($scope, $message);

            return $message;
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
