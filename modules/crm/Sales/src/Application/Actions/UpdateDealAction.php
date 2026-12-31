<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

final readonly class UpdateDealInput
{
    public function __construct(
        #[FromRoute]
        public string $dealId,
        public int $expectedVersion,
        public ?string $title = null,
        public ?int $amountMinor = null,
        public ?string $amountCurrency = null,
        public ?string $clientCompanyId = null,
    ) {}
}

final readonly class UpdateDealOutput
{
    public function __construct(
        public string $dealId,
        public string $title,
        public int $amountMinor,
        public string $amountCurrency,
        public int $version,
    ) {}
}

#[Operation(
    id: 'sales.deals.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Update deal fields under OCC If-Match version fencing.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/sales/deals/{dealId}')]
#[ExposeWire(path: '/internal/v1/sales/deals/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_update_deal',
    description: 'Update Sales deal title, amount, or client company with OCC version check.',
)]
#[RequiresPermission(permissionKey: 'sales.deal.edit', resourceParam: 'dealId')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class UpdateDealAction
{
    public function __construct(
        private DealRepository $deals,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateDealInput $input, OperationContext $ctx): UpdateDealOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Updating a deal requires an active company scope.',
        );

        $changes = [];
        if ($input->title !== null) {
            if (trim($input->title) === '') {
                throw SalesProblems::invalidInput('Deal title must not be empty.');
            }
            $changes['title'] = trim($input->title);
        }
        if ($input->amountMinor !== null) {
            if ($input->amountMinor < 0) {
                throw SalesProblems::invalidInput('Deal amount_minor must be >= 0.');
            }
            $changes['amount_minor'] = $input->amountMinor;
        }
        if ($input->amountCurrency !== null) {
            if (preg_match('/^[A-Z]{3}$/D', $input->amountCurrency) !== 1) {
                throw SalesProblems::invalidInput('Deal amount_currency must be an ISO 4217 alpha-3 code.');
            }
            $changes['amount_currency'] = $input->amountCurrency;
        }
        if ($input->clientCompanyId !== null) {
            $changes['client_company_id'] = $input->clientCompanyId;
        }

        if ($changes === []) {
            throw SalesProblems::invalidInput('At least one updatable deal field must be provided.');
        }

        $updated = $this->deals->saveWithVersion($companyId, $input->dealId, $input->expectedVersion, $changes);

        return new UpdateDealOutput(
            dealId: (string) $updated['id'],
            title: (string) ($updated['title'] ?? $updated['name'] ?? ''),
            amountMinor: (int) ($updated['amount_minor'] ?? 0),
            amountCurrency: (string) ($updated['amount_currency'] ?? 'RUB'),
            version: (int) ($updated['version'] ?? ($input->expectedVersion + 1)),
        );
    }
}
