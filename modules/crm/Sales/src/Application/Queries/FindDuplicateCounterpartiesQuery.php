<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DuplicateFinder;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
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

final readonly class FindDuplicateCounterpartiesInput
{
    public function __construct(
        public string $entityKind,
        public ?string $inn = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $query = null,
        public int $limit = 20,
    ) {}
}

final readonly class DuplicateCounterpartyCandidate
{
    public function __construct(
        public string $id,
        public string $entityKind,
        public string $title,
        public ?string $matchedBy = null,
    ) {}
}

final readonly class FindDuplicateCounterpartiesOutput
{
    /**
     * @param list<DuplicateCounterpartyCandidate> $candidates
     */
    public function __construct(
        public array $candidates,
    ) {}
}

#[Operation(
    id: 'sales.counterparties.find_duplicates',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Find duplicate Sales companies or contacts by normalized INN, email, phone, or name.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/counterparties/find-duplicates')]
#[ExposeWire(path: '/internal/v1/sales/counterparties/find-duplicates', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sales_find_duplicates',
    description: 'Find duplicate Sales companies or contacts for safe deduplication.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.entity.view')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class FindDuplicateCounterpartiesQuery
{
    public function __construct(
        private DuplicateFinder $duplicates,
    ) {}

    #[\NoDiscard]
    public function execute(FindDuplicateCounterpartiesInput $input, OperationContext $ctx): FindDuplicateCounterpartiesOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Duplicate search requires an active company scope.',
        );

        $kind = strtolower(trim($input->entityKind));
        if ($kind !== 'company' && $kind !== 'contact') {
            throw SalesProblems::invalidInput('Duplicate search entity_kind must be company or contact.');
        }

        $rows = $this->duplicates->findDuplicates(
            companyId: $companyId,
            entityKind: $kind,
            inn: $input->inn,
            email: $input->email,
            phone: $input->phone,
            query: $input->query,
            limit: max(1, min(50, $input->limit)),
        );

        $candidates = [];
        foreach ($rows as $row) {
            $candidates[] = new DuplicateCounterpartyCandidate(
                id: (string) $row['id'],
                entityKind: $kind,
                title: (string) ($row['title'] ?? $row['full_name'] ?? $row['name'] ?? ''),
                matchedBy: isset($row['matched_by']) && is_string($row['matched_by']) ? $row['matched_by'] : null,
            );
        }

        return new FindDuplicateCounterpartiesOutput(candidates: $candidates);
    }
}
