<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Projects\Application\Dtos\CreatedProjectOutput;
use FlexCrm\Modules\Projects\Application\Dtos\CreateProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectWorkspaceInput;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Infrastructure\Outbox\ProjectOutboxWorker;
use FlexCrm\Modules\Projects\Infrastructure\Repositories\ProjectWorkspaceRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;

final readonly class ProjectWorkspaceAction
{
    private const array FIELDS = [
        'id', 'company_id', 'code', 'name', 'owner_id', 'description', 'department_id', 'group_id', 'default_task_type_id',
        'auto_schedule_dag', 'status', 'visibility', 'version', 'acl_epoch', 'provisioning_state', 'operation_id',
        'drive_id', 'chat_space_id', 'feed_group_id', 'goal', 'startsOn', 'endsOn', 'tags', 'guestScope',
        'switches', 'switches.drive', 'switches.chat', 'switches.tasks', 'switches.feed', 'switches.notifications',
        'memberRefs', 'memberRefs.userId', 'memberRefs.role', 'capabilities', 'fence_pending', 'resources',
        'resources.drive', 'resources.chat', 'resources.feed', 'user_id', 'role', 'action', 'retry_operation_id',
    ];

    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private ProjectWorkspaceRepository $repository,
        private ProjectOutboxWorker $worker,
        private ScopedDatabasePort $database,
        private \Illuminate\Http\Request $request,
        private bool $inlineDelivery = false,
    ) {}

    private function authorize(OperationContext $ctx, ?array $input = null, string $permission = 'tsk.project.manage'): PreparedAuthorization
    {
        $grant = $this->access->prepare($permission, self::FIELDS, feature: 'tasks.processes.enabled',
            input: $input, resource: ['company_id' => $ctx->activeCompanyId?->value], collection: $input === null);
        if ($grant->staleEntitlements || $grant->accountId !== $ctx->accountId->value || $grant->companyId !== $ctx->activeCompanyId?->value
            || $grant->actorId !== $ctx->actorUserId->value || $grant->activeRoleId !== $ctx->activeRoleId?->value
            || $grant->policyEpoch !== $ctx->policyEpoch || $ctx->isExpired(hrtime(true))
            || !$grant->allowsWholeCompany()) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.authorization_denied', 'Project access is unavailable.');
        }

        return $grant;
    }

    private function readable(PreparedAuthorization $grant, array $row): array
    {
        $proof = $this->request->attributes->get(\FlexCrm\Modules\Organization\Contracts\AccessProof::REQUEST_ATTRIBUTE);
        if (!$proof?->allows('projects.member.manage')) {
            $row['capabilities'] = array_values(array_diff($row['capabilities'], ['members']));
        }

        return $this->fields->projectRead($grant->fields, $row);
    }

    public function execute(ProjectWorkspaceInput $in, OperationContext $ctx): array
    {
        $grant = $this->authorize($ctx);

        return $this->access->execute($grant, function (Connection $db) use ($in, $grant): array {
            $rows = $this->repository->workspace($db, $grant, $in->id, null);
            if (!$rows) {
                throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
            }

            return $this->readable($grant, $rows[0]);
        });
    }

    public function page(OperationContext $ctx, ?string $after): array
    {
        $grant = $this->authorize($ctx);

        return $this->access->execute($grant, fn (Connection $db): array => array_map(
            fn (array $row) => $this->readable($grant, $row),
            $this->repository->workspace($db, $grant, null, $after),
        ));
    }

    public function create(OperationContext $ctx, CreateProjectInput $in, array $legacy): CreatedProjectOutput
    {
        if (($in->ownerId !== null && !UuidV7::isValid(strtolower($in->ownerId)))
            || mb_strlen($in->goal ?? '') > 500 || mb_strlen($in->description ?? '') > 12000
            || trim($in->name) === '' || !in_array($in->visibility, Project::ALLOWED_VISIBILITIES, true)
            || !in_array($in->status ?? 'active', ['active', 'archived'], true)
            || $in->guestScope !== 'assigned_or_followed_only'
            || count($in->memberRefs) > 100 || !array_is_list($in->memberRefs)
            || count($in->tags) > 20 || !array_is_list($in->tags)
            || array_filter($in->tags, static fn ($tag) => !is_string($tag) || trim($tag) === '' || mb_strlen($tag) > 64)
            || array_diff(array_keys($in->switches), ['drive', 'chat', 'tasks', 'feed', 'notifications'])
            || array_filter($in->switches, static fn ($value) => !is_bool($value))
            || ($in->startsOn && $in->endsOn && $in->startsOn > $in->endsOn)) {
            throw self::invalid();
        }
        foreach ([$in->startsOn, $in->endsOn] as $date) {
            if ($date !== null && (\DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: null)?->format('Y-m-d') !== $date) {
                throw self::invalid();
            }
        }
        $people = [];
        foreach ($in->memberRefs as $item) {
            if (is_string($item)) {
                $item = ['userId' => $item, 'role' => 'project_member'];
            }
            if (!is_array($item) || !is_string($item['userId'] ?? null) || !UuidV7::isValid($item['userId'])
                || isset($people[$item['userId']]) || array_diff(array_keys($item), ['userId', 'role'])
                || !in_array($item['role'] ?? null, ['project_member', 'project_moderator', 'external_guest'], true)) {
                throw self::invalid();
            }
            $people[$item['userId']] = $item;
        }
        $fields = $legacy + [
            'visibility' => $in->visibility, 'memberRefs' => array_values($people), 'switches' => $in->switches,
            'guestScope' => $in->guestScope, 'goal' => $in->goal, 'startsOn' => $in->startsOn, 'endsOn' => $in->endsOn, 'tags' => $in->tags,
        ];
        $grant = $this->authorize($ctx, $fields);
        $members = $people || ($in->ownerId !== null && $in->ownerId !== $grant->actorId)
            ? $this->authorize($ctx, ['memberRefs' => $fields['memberRefs']], 'projects.member.manage') : null;

        $created = $this->access->execute($grant, function (Connection $db) use ($grant, $ctx, $fields, $members): CreatedProjectOutput {
            $create = fn () => $this->repository->create($db, $ctx, $grant, $fields);

            return $members === null ? $create() : $this->access->execute($members, $create);
        });
        $this->deliverLocally($ctx, $grant, $created->id, $created->operationId);

        return $created;
    }

    /** A workstation without a queue consumer uses the same committed, fenced intent as the worker. */
    private function deliverLocally(OperationContext $ctx, PreparedAuthorization $grant, string $project, string $operation): void
    {
        if (!$this->inlineDelivery || $ctx->isExpired(hrtime(true))) {
            return;
        }
        $event = $this->database->run(fn () =>
            $this->repository->deliveryId($this->database->connection(), $grant, $project, $operation));
        if ($event !== null) {
            $this->deliver($ctx, $event);
        }
    }

    private function deliver(OperationContext $ctx, string $event): bool
    {
        $budget = WireDeadlineBudget::start($ctx->remainingBudgetMs(hrtime(true)));
        $db = $this->database->run($this->database->connection(...));
        $stats = $this->worker->processBatch($db, 'projects-http', 1, budget: $budget, onlyEvent: $event);

        return $stats['published'] === 1;
    }

    public function change(OperationContext $ctx, string $id, string $kind, array $fields, ?int $expected): array
    {
        $membership = in_array($kind, ['membership', 'legacy_membership'], true);
        if ($membership && (!UuidV7::isValid($fields['user_id']) || !in_array($fields['action'], ['add', 'upsert', 'remove', 'join'], true)
            || !in_array($fields['role'], ['project_member', 'project_moderator', 'external_guest', 'member', 'moderator', 'guest'], true))) {
            throw self::invalid();
        }
        if ($kind === 'update' && (trim($fields['name'] ?? 'x') === '' || (isset($fields['name']) && mb_strlen($fields['name']) > 255)
            || (isset($fields['code']) && !preg_match('/\A[A-Z0-9_-]{2,16}\z/', $fields['code']))
            || (isset($fields['visibility']) && !in_array($fields['visibility'], Project::ALLOWED_VISIBILITIES, true))
            || !in_array($fields['status'] ?? 'active', ['active', 'archived'], true)
            || (isset($fields['retry_operation_id']) && (count($fields) !== 1 || !UuidV7::isValid($fields['retry_operation_id']))))) {
            throw self::invalid();
        }
        $permission = $membership && $fields['action'] !== 'join' ? 'projects.member.manage' : 'tsk.project.manage';
        if ($membership && $fields['action'] === 'join'
            && ($fields['user_id'] !== $ctx->actorUserId->value || $fields['role'] !== 'project_member')) {
            throw self::invalid();
        }
        $grant = $this->authorize($ctx, $fields, $permission);
        $result = $this->access->execute($grant, fn (Connection $db) =>
            $this->repository->change($db, $ctx, $grant, $id, $kind, $fields, $expected));
        if (isset($fields['retry_operation_id'])) {
            $this->deliverLocally($ctx, $grant, $id, $fields['retry_operation_id']);
        }
        if (isset($result['pending_id'])) {
            if (!$this->deliver($ctx, $result['pending_id'])) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'projects.fence_pending', 'Project restrictions await confirmation.',
                    retryable: true, httpStatusOverride: 503);
            }
        }

        $response = $this->fields->projectRead($grant->fields, $result['response']);
        ksort($response);

        return $response;
    }

    private static function invalid(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid project parameters.');
    }
}
