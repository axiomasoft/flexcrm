<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\CompanyRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\ContactRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetSalesEntityCardInput
{
    public function __construct(
        #[FromRoute]
        public string $entityType,
        #[FromRoute]
        public string $entityId,
    ) {}
}

final readonly class GetSalesEntityCardOutput
{
    /**
     * @param array<string, string|int|bool|null> $fields
     * @param list<string> $_fls_masked_fields
     */
    public function __construct(
        public string $entityType,
        public string $entityId,
        public array $fields,
        public array $_fls_masked_fields = [],
        public int $version = 1,
    ) {}
}

/**
 * ReadOnly card lookup for Sales entities (`sales.entities.get_card` / `sales_get_entity_card`) with 4-contour FLS projection.
 */
#[Operation(
    id: 'sales.entities.get_card',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Read a single Sales entity card with 4-contour FLS field projection and masking.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/entities/{entityType}/{entityId}')]
#[ExposeWire(path: '/internal/v1/sales/entities/get-card', allowedCallers: ['crm', 'ai', 'messenger'], mutation: false)]
#[ExposeMcp(
    name: 'sales_get_entity_card',
    description: 'Read a projected Sales entity card (company, contact, request, lead, or deal) with FLS masking.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.entity.view', resourceParam: 'entityId')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class GetSalesEntityCardQuery
{
    /**
     * @param (Closure(string, OperationContext): array{hidden?: list<string>, masked?: list<string>})|null $flsPolicyResolver
     */
    public function __construct(
        private CompanyRepository $companies,
        private ContactRepository $contacts,
        private LeadRequestRepository $requests,
        private LeadRepository $leads,
        private DealRepository $deals,
        private ?Closure $flsPolicyResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetSalesEntityCardInput $input, OperationContext $ctx): GetSalesEntityCardOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Reading a Sales entity card requires an active company scope.',
        );

        $normalized = strtolower(trim($input->entityType));
        if (str_starts_with($normalized, 'sales.')) {
            $normalized = substr($normalized, 6);
        }

        $record = null;
        if ($normalized === 'company') {
            $record = $this->companies->findById($companyId, $input->entityId);
        } elseif ($normalized === 'contact') {
            $record = $this->contacts->findById($companyId, $input->entityId);
        } elseif ($normalized === 'request') {
            $record = $this->requests->findById($companyId, $input->entityId);
        } elseif ($normalized === 'lead') {
            $record = $this->leads->findById($companyId, $input->entityId);
        } elseif ($normalized === 'deal') {
            $record = $this->deals->findById($companyId, $input->entityId);
        } else {
            throw SalesProblems::invalidInput('Unsupported Sales entity_type.');
        }

        if ($record === null) {
            throw SalesProblems::fromCode('entity_not_found', 404, 'Sales entity does not exist or is not visible.');
        }

        $serverPolicy = $this->flsPolicyResolver !== null
            ? ($this->flsPolicyResolver)('sales.'.$normalized, $ctx)
            : [];
        $hidden = array_fill_keys($serverPolicy['hidden'] ?? [], true);
        $masked = array_fill_keys($serverPolicy['masked'] ?? [], true);
        if ($ctx->channel === 'mcp' && isset($record['inn']) && ! isset($hidden['inn'])) {
            $masked['inn'] = true;
        }

        /** @var array<string, string|int|bool|null> $projected */
        $projected = [];
        /** @var list<string> $maskedKeys */
        $maskedKeys = [];

        foreach ($record as $key => $value) {
            $keyStr = (string) $key;
            if (isset($hidden[$keyStr])) {
                continue;
            }
            if (isset($masked[$keyStr])) {
                $projected[$keyStr] = '***';
                $maskedKeys[] = $keyStr;

                continue;
            }
            if ($value === null || is_string($value) || is_int($value) || is_bool($value)) {
                $projected[$keyStr] = $value;
            }
        }

        sort($maskedKeys, SORT_STRING);

        return new GetSalesEntityCardOutput(
            entityType: 'sales.'.$normalized,
            entityId: $input->entityId,
            fields: $projected,
            _fls_masked_fields: $maskedKeys,
            version: (int) ($record['version'] ?? 1),
        );
    }
}
