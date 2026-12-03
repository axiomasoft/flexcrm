<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Conversation\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Conversation\Ports\ConversationRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final readonly class ListConversationsAction
{
    private const array FIELDS = [
        'id', 'channel_type', 'status', 'assigned_user_id', 'version', 'queue_department_id',
        'match_confidence', 'priority_rank', 'unread_count', 'last_message_at', 'sla_due_at',
    ];

    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private ConversationRepository $conversations,
    ) {}

    /** @return list<array<string, mixed>> */
    public function execute(?string $department, ?string $after): array
    {
        $auth = $this->access->prepare('crm.conversation.edit', self::FIELDS, collection: true);
        if (!in_array($auth->dataScope, ['company', 'holding_subtree', 'holding_all'], true)
            || $auth->condition !== [] || $auth->stageScope !== []) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'The conversation queue is unavailable.');
        }

        $rows = $this->access->execute($auth, fn ($db): array => $this->conversations->page($db, $auth->companyId, $department, $after));

        return array_map(fn (array $row): array => $this->fields->projectRead($auth->fields, $row), $rows);
    }
}
