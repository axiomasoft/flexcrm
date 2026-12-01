<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Conversation\Actions;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Crm\Application\Conversation\Ports\ConversationRepository;
use FlexCrm\Modules\Crm\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;

final readonly class ClaimConversationAction
{
    /** @var list<string> */
    public const array FIELDS = ['id', 'status', 'assigned_user_id', 'version', 'queue_department_id'];

    public function __construct(
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $fields,
        private SalesCommandReplay $replay,
        private ConversationRepository $conversations,
    ) {}

    /** @return array<string, mixed>|null */
    public function execute(?string $department, ?string $id, ?int $version, array $command): ?array
    {
        $auth = $this->access->prepare('crm.conversation.edit', self::FIELDS, input: []);
        if (!in_array($auth->dataScope, ['company', 'holding_subtree', 'holding_all'], true)
            || $auth->condition !== [] || $auth->stageScope !== []) {
            throw new CrmProblem('authorization_denied', 403, 'The conversation queue is unavailable.');
        }

        $receipt = $this->access->execute($auth, fn ($db): array =>
            $this->replay->execute($auth->companyId, 'inbox:claim:'.$auth->actorId, $command, function () use ($auth, $db, $department, $id, $version): array {
                $claim = $id === null
                    ? $this->conversations->claimNext($db, $auth->companyId, $auth->actorId, $department)
                    : ($this->conversations->claim($db, $auth->companyId, $auth->actorId, $department, $id, $version ?? 0)
                        ?? throw new CrmProblem('resource_not_found', 404, 'The conversation was not found.'));

                return ['claim' => $claim];
            }));

        return $receipt['claim'] === null ? null : $this->fields->projectRead($auth->fields, $receipt['claim']);
    }
}
