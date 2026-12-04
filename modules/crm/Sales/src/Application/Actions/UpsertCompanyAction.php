<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\CompanyRepository;
use FlexCrm\Modules\Sales\Domain\Counterparty\Inn;
use FlexCrm\Modules\Sales\Domain\Counterparty\Kpp;
use FlexCrm\Modules\Sales\Domain\Counterparty\Ogrn;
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
use InvalidArgumentException;

final readonly class UpsertCompanyInput
{
    public function __construct(
        public string $title,
        public string $inn,
        public ?string $kpp = null,
        public ?string $ogrn = null,
    ) {}
}

final readonly class UpsertCompanyOutput
{
    public function __construct(
        public string $companyRecordId,
        public string $title,
        public string $inn,
        public bool $created,
        public int $version,
    ) {}
}

#[Operation(
    id: 'sales.companies.upsert',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Idempotently upsert a Sales counterparty company by INN via PG 19 ON CONFLICT DO SELECT.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/companies/upsert')]
#[ExposeWire(path: '/internal/v1/sales/companies/upsert', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_upsert_company',
    description: 'Idempotently upsert a counterparty company by INN without XID burn.',
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.company.edit')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class UpsertCompanyAction
{
    public function __construct(
        private CompanyRepository $companies,
    ) {}

    #[\NoDiscard]
    public function execute(UpsertCompanyInput $input, OperationContext $ctx): UpsertCompanyOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Upserting a company requires an active company scope.',
        );

        if (trim($input->title) === '') {
            throw SalesProblems::invalidInput('Company title must not be empty.');
        }

        try {
            $inn = (new Inn(trim($input->inn)))->value;
            if ($input->kpp !== null && trim($input->kpp) !== '') {
                new Kpp(trim($input->kpp));
            }
            if ($input->ogrn !== null && trim($input->ogrn) !== '') {
                new Ogrn(trim($input->ogrn));
            }
        } catch (InvalidArgumentException $e) {
            throw SalesProblems::invalidInput($e->getMessage());
        }

        $result = $this->companies->upsertByIdentifier(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            ownerUserId: $ctx->actorUserId->value,
            normalizedType: 'inn',
            normalizedValue: $inn,
            attributes: [
                'title' => trim($input->title),
                'inn' => $inn,
                'kpp' => $input->kpp,
                'ogrn' => $input->ogrn,
                'dept_path' => $ctx->orgScopeLtree ?? 'root',
            ],
            ctx: $ctx,
        );

        $record = $result['record'];

        return new UpsertCompanyOutput(
            companyRecordId: (string) $record['id'],
            title: (string) ($record['title'] ?? $record['name'] ?? $input->title),
            inn: (string) ($record['inn'] ?? $inn),
            created: $result['created'],
            version: (int) ($record['version'] ?? 1),
        );
    }
}
