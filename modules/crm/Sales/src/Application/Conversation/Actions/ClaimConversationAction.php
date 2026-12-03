<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Conversation\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Conversation\Ports\ConversationRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final readonly class ClaimConversationAction
{
    /** @var list<string> */
    public const array FIELDS = ['id', 'status', 'assigned_user_id', 'version', 'queue_department_id'];

    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private SalesCommandReplay $replay,
        private ConversationRepository $conversations,
    ) {}

    /** @return array<string, mixed>|null */
    public function execute(?string $department, ?string $id, ?int $version, array $command): ?array
    {
        $auth = $this->access->prepare('crm.conversation.edit', self::FIELDS, input: []);
        if (!in_array($auth->dataScope, ['company', 'holding_subtree', 'holding_all'], true)
            || $auth->condition !== [] || $auth->stageScope !== []) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'The conversation queue is unavailable.');
        }

        $receipt = $this->access->execute($auth, fn ($db): array =>
            $this->replay->execute($auth->companyId, 'inbox:claim:'.$auth->actorId, $command, function () use ($auth, $db, $department, $id, $version): array {
                $claim = $id === null
                    ? $this->conversations->claimNext($db, $auth->companyId, $auth->actorId, $department)
                    : ($this->conversations->claim($db, $auth->companyId, $auth->actorId, $department, $id, $version ?? 0)
                        ?? throw SalesProblems::fromCode('resource_not_found', 404, 'The conversation was not found.'));

                return ['claim' => $claim];
            }));

        return $receipt['claim'] === null ? null : $this->fields->projectRead($auth->fields, $receipt['claim']);
    }
}
