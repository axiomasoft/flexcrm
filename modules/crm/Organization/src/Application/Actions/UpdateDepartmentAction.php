<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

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

final readonly class UpdateDepartmentInput
{
    public function __construct(
        public string $departmentId,
        public ?string $name = null,
        public ?string $code = null,
        public ?string $headUserUuid = null,
        public ?int $sortOrder = null,
    ) {}
}

final readonly class UpdateDepartmentOutput
{
    public function __construct(
        public string $departmentId,
        public string $name,
        public ?string $code,
        public bool $updated,
    ) {}
}

#[Operation(
    id: 'org.departments.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    summary: 'Update department metadata (name, code, head user, or sort order).',
)]
#[ExposeMcp(
    name: 'org_update_department',
    description: 'Update metadata of an existing department within the active company.',
    idempotentHint: true,
)]
#[RequiresPermission('org.department.edit')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class UpdateDepartmentAction
{
    /**
     * @param ?Closure(string, string, ?string, ?string, ?string, ?int): array{name: string, code: ?string} $departmentUpdater
     */
    public function __construct(
        private ?Closure $departmentUpdater = null,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateDepartmentInput $in, OperationContext $ctx): UpdateDepartmentOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Updating a department requires an active company context.',
        );

        if ($this->departmentUpdater === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.department_updater_unbound',
                detail: 'Department updater is not bound in the current runtime context.',
            );
        }

        $res = ($this->departmentUpdater)($companyId, $in->departmentId, $in->name, $in->code, $in->headUserUuid, $in->sortOrder);

        return new UpdateDepartmentOutput(
            departmentId: $in->departmentId,
            name: (string) $res['name'],
            code: $res['code'],
            updated: true,
        );
    }
}
