<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class SavePersonnelDraftInput
{
    /** @param array<string, mixed> $fields */
    public function __construct(
        public string $draft,
        public string $legalEntityRef,
        public string $templateRevision,
        public array $fields = [],
        public ?int $expectedVersion = null,
    ) {
        PreparePersonnelCaseInput::assertUuid($draft, 'draft');
        PreparePersonnelCaseInput::assertUuid($legalEntityRef, 'legalEntityRef');
        PreparePersonnelCaseInput::assertUuid($templateRevision, 'templateRevision');
        if ($expectedVersion !== null && $expectedVersion < 0) {
            throw WorkflowsProblems::fromCode('invalid_expected_version', 422, 'expectedVersion must be >= 0.');
        }
    }

    /** @return array<string, mixed> */
    public function canonicalPayload(): array
    {
        return array_filter([
            'draft' => strtolower($this->draft),
            'expectedVersion' => $this->expectedVersion,
            'fields' => $this->fields,
            'legalEntityRef' => strtolower($this->legalEntityRef),
            'templateRevision' => strtolower($this->templateRevision),
        ], static fn (mixed $v): bool => $v !== null);
    }
}

#[Operation(
    id: 'workflows.signing.personnel.save_draft',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Save or update an employee personal personnel draft',
)]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/processes/signing/personnel-drafts/{draft}', successStatus: 200)]
#[RequiresPermission('workflows.signing.personnel.draft')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
final readonly class SavePersonnelDraftAction
{
    public function __construct(
        private AccessPipeline $access,
        private PreparePersonnelCaseRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(SavePersonnelDraftInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.personnel.draft',
            fields: ['draft', 'legalEntityRef', 'templateRevision', 'fields', 'expectedVersion'],
            feature: 'tasks.dynamic_workflows',
            input: $in->canonicalPayload(),
        );

        $saved = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->saveDraft(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                caseId: $in->draft,
                legalEntityRef: $in->legalEntityRef,
                templateRevision: $in->templateRevision,
                fields: $in->fields,
                expectedVersion: $in->expectedVersion,
            ),
        );

        return new WorkflowPayloadOutput([
            'caseRef' => $saved['caseRef'],
            'state' => $saved['state'],
            'version' => $saved['version'],
        ]);
    }
}
