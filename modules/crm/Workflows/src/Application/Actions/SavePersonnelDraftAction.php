<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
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
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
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
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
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
