<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class DecidePersonnelDraftInput
{
    public function __construct(
        public string $draft,
        public string $decision,
        public int $expectedVersion,
    ) {
        PreparePersonnelCaseInput::assertUuid($draft, 'draft');
        if (!in_array($decision, ['confirm', 'cancel'], true)) {
            throw WorkflowsProblems::fromCode('invalid_decision', 422, 'decision must be confirm or cancel.');
        }
        if ($expectedVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_expected_version', 422, 'expectedVersion must be >= 1.');
        }
    }

    /** @return array<string, mixed> */
    public function canonicalPayload(): array
    {
        return [
            'decision' => $this->decision,
            'draft' => strtolower($this->draft),
            'expectedVersion' => $this->expectedVersion,
        ];
    }
}

#[Operation(
    id: 'workflows.signing.personnel.decide_draft',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Confirm or cancel an employee personal personnel draft',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/personnel-drafts/{draft}/decision', successStatus: 200)]
#[RequiresPermission('workflows.signing.personnel.draft')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
final readonly class DecidePersonnelDraftAction
{
    public function __construct(
        private AccessPipeline $access,
        private PreparePersonnelCaseRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(DecidePersonnelDraftInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.personnel.draft',
            fields: ['draft', 'decision', 'expectedVersion'],
            feature: 'tasks.dynamic_workflows',
            input: $in->canonicalPayload(),
        );

        $decided = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->decideDraft(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                caseId: $in->draft,
                decision: $in->decision,
                expectedVersion: $in->expectedVersion,
            ),
        );

        return new WorkflowPayloadOutput($decided);
    }
}
