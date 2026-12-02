<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\SearchMessagesHandler;
use FlexCrm\Modules\Messenger\Application\Dto\{MessengerMessageItemDto, SearchMessagesInput, SearchMessagesOutput};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityMessageSearch;
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'messenger.messages.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Full-text search across accessible messenger channels and entity discussions.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/messenger/messages/search')]
#[ExposeWire(path: '/internal/v1/messenger/messages/search', allowedCallers: ['messenger', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_discussion_search_messages', description: 'Search visible messenger messages.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.search')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class SearchMessagesQuery
{
    public function __construct(
        private ?EntityMessageSearch $search = null,
        private ?SearchMessagesHandler $handler = null,
    ) {}

    #[\NoDiscard]
    public function execute(SearchMessagesInput $input, OperationContext $ctx): SearchMessagesOutput
    {
        if (trim($input->query) === '' || $input->limit < 1 || $input->limit > 50) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_search_query', 'Search query or limit is invalid.');
        }
        if ($this->search === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.search_unavailable', 'Message search port is unavailable.');
        }

        $access = MessengerOperationScope::access($ctx, ['comms.messenger.enabled', 'comms.channel.read']);
        $query = trim($input->query);
        $rows = $this->handler !== null
            ? $this->handler->handle($access, $query, $input->limit)
            : $this->search->candidates($access, $query, $input->limit);

        $items = array_map(
            static function (object|array $row): MessengerMessageItemDto {
                $r = (array) $row;

                return new MessengerMessageItemDto(
                    (string) ($r['message_id'] ?? $r['id'] ?? ''),
                    (string) ($r['chatom_channel_id'] ?? $r['channel_id'] ?? ''),
                    (string) ($r['sender_id'] ?? ''),
                    (string) ($r['headline'] ?? $r['body'] ?? ''),
                    (int) ($r['position'] ?? 0),
                    (string) ($r['message_visibility'] ?? 'internal_team'),
                    (string) ($r['message_created_at'] ?? $r['created_at'] ?? ''),
                );
            },
            $rows,
        );

        return new SearchMessagesOutput(array_values($items));
    }
}
