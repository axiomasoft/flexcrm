<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetFlsMaskInput
{
    public function __construct(
        public string $entityTypeKey,
        public ?string $targetRoleUuid = null,
    ) {}
}

final readonly class FlsFieldPolicyItem
{
    public function __construct(
        public string $fieldName,
        public string $accessMode,
    ) {}
}

final readonly class GetFlsMaskOutput
{
    /**
     * @param list<FlsFieldPolicyItem> $fields
     */
    public function __construct(
        public string $entityTypeKey,
        public array $fields,
    ) {}
}

#[Operation(
    id: 'access.fls.get_mask',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return field-level visibility and editability mask for an entity type and active role.',
)]
#[ExposeMcp(
    name: 'access_get_fls_mask',
    description: 'Inspect field-level security (hidden, read_only, editable) policies for an entity type.',
    readOnlyHint: true,
)]
#[RequiresPermission('access.fls.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetFlsMaskQuery
{
    /**
     * @param ?Closure(string, string, string): list<array{field_name: string, access_mode: string}> $flsMaskReader
     */
    public function __construct(
        private ?Closure $flsMaskReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetFlsMaskInput $in, OperationContext $ctx): GetFlsMaskOutput
    {
        if ($this->flsMaskReader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.fls_mask_reader_unbound',
                detail: 'FLS mask reader is not bound in the current runtime context.',
            );
        }

        $roleUuid = $in->targetRoleUuid ?? $ctx->activeRoleId?->value ?? '';
        if ($roleUuid === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.active_role_required',
                detail: 'Resolving FLS mask requires an active role.',
            );
        }

        $rows = ($this->flsMaskReader)($ctx->accountId->value, $roleUuid, $in->entityTypeKey);
        $items = [];
        foreach ($rows as $row) {
            $items[] = new FlsFieldPolicyItem(
                fieldName: (string) $row['field_name'],
                accessMode: (string) $row['access_mode'],
            );
        }

        return new GetFlsMaskOutput(
            entityTypeKey: $in->entityTypeKey,
            fields: $items,
        );
    }
}
