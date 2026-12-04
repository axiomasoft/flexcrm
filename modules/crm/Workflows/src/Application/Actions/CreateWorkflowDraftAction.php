<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Application\Services\DagAcyclicityValidator;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowDefinitionRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinition;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class CreateWorkflowDraftInput
{
    public function __construct(
        public string $code,
        public string $title,
        public string $entityType,
        public string $graphJson,
        public string $runtimeBackend = 'pg_dag',
        public int $maxReworkRounds = 10,
    ) {}
}

final readonly class CreateWorkflowDraftOutput
{
    public function __construct(
        public string $definitionId,
        public string $versionId,
        public int $versionNo,
        public string $graphHash,
        public int $nodeCount,
        public int $maxDepth,
    ) {}
}

#[Operation(
    id: 'workflows.definitions.create_draft',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a validated DAG workflow draft definition (depth <= 64, nodes <= 200, acyclic).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/definitions/drafts', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/workflows/definitions/create-draft', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'workflows_create_draft_from_prompt',
    description: 'Create a workflow DAG draft validated for acyclicity (WITH RECURSIVE CYCLE, depth<=64, nodes<=200).',
    idempotentHint: false,
)]
#[RequiresPermission(permissionKey: 'workflows.definition.edit')]
#[RequiresEntitlement(featureKey: 'workflows.dynamic.enabled', appSlot: 'plan:base')]
final readonly class CreateWorkflowDraftAction
{
    public function __construct(
        private WorkflowDefinitionRepository $definitions,
        private DagAcyclicityValidator $dagValidator,
    ) {}

    #[\NoDiscard]
    public function execute(CreateWorkflowDraftInput $input, OperationContext $ctx): CreateWorkflowDraftOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        if (! in_array($input->runtimeBackend, ['pg_dag', 'temporal'], true)) {
            throw WorkflowsProblems::fromCode('invalid_runtime_backend', 422, 'runtimeBackend must be pg_dag or temporal.');
        }

        $graph = json_decode($input->graphJson, true);
        if (! is_array($graph)) {
            throw WorkflowsProblems::fromCode('dag_invalid', 422, 'graphJson must decode to a DAG object.');
        }

        $stats = $this->dagValidator->validate($graph);
        $canonicalHash = hash('sha256', json_encode($graph, JSON_THROW_ON_ERROR));

        $existing = $this->definitions->findByCode($companyId, $input->code);
        $definitionId = $existing?->id ?? UuidV7::generate();
        $nextVersion = ($existing?->activeVersion ?? 0) + 1;

        $definition = new WorkflowDefinition(
            id: $definitionId,
            companyId: $companyId,
            code: $input->code,
            title: $input->title,
            entityType: $input->entityType,
            activeVersion: $existing?->activeVersion ?? 1,
            status: $existing?->status ?? 'draft',
        );

        /** @var array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $validatedGraph */
        $validatedGraph = $graph;
        $version = new WorkflowDefinitionVersion(
            id: UuidV7::generate(),
            companyId: $companyId,
            definitionId: $definitionId,
            versionNo: $nextVersion,
            status: 'draft',
            runtimeBackend: $input->runtimeBackend,
            graphJson: $validatedGraph,
            graphHash: $canonicalHash,
            maxReworkRounds: max(1, min(25, $input->maxReworkRounds)),
        );

        $saved = $this->definitions->saveDefinitionWithDraftVersion($definition, $version);

        return new CreateWorkflowDraftOutput(
            definitionId: $definitionId,
            versionId: $saved->id,
            versionNo: $saved->versionNo,
            graphHash: $saved->graphHash,
            nodeCount: $stats['node_count'],
            maxDepth: $stats['max_depth'],
        );
    }
}
