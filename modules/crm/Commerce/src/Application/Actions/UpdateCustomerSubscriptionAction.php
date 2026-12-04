<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzSubscriptionGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\ClientSubscription;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialDocumentPostedEvent;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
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

final readonly class UpdateCustomerSubscriptionInput
{
    public function __construct(
        #[FromRoute]
        public string $subscriptionId,
        public string $operation,
        public int $expectedVersion,
        public ?string $planCode = null,
        public ?string $billingCycle = null,
    ) {}
}

final readonly class UpdateCustomerSubscriptionOutput
{
    public function __construct(
        public string $subscriptionId,
        public string $status,
        public string $planCode,
        public string $billingCycle,
        public int $amountMinor,
        public string $currency,
        public int $newVersion,
    ) {}
}

#[Operation(
    id: 'commerce.subscriptions.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Update, pause, resume, or cancel a customer B2B subscription (AlwaysTwoPhase HITL at1:).',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/commerce/subscriptions/{subscriptionId}')]
#[ExposeWire(path: '/internal/v1/commerce/subscriptions/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'commerce_manage_subscription',
    description: 'Update, pause, resume, or cancel a customer B2B subscription (AlwaysTwoPhase HITL at1:).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: false,
)]
#[RequiresPermission(permissionKey: 'commerce.subscription.manage', resourceParam: 'subscriptionId')]
#[RequiresEntitlement(featureKey: 'commerce.subscriptions.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class UpdateCustomerSubscriptionAction
{
    public function __construct(
        private OrderRepository $orders,
        private CommerzSubscriptionGateway $subscriptions,
        private ?CommerceOutboxPublisher $outbox = null,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateCustomerSubscriptionInput $input, OperationContext $ctx): UpdateCustomerSubscriptionOutput
    {
        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'commerce.confirmation_required',
                detail: 'Managing a customer subscription requires an AlwaysTwoPhase HITL ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Managing a customer subscription requires an active company scope.',
        );

        $existing = $this->orders->findSubscriptionById($companyId, $input->subscriptionId)
            ?? throw CommerceProblems::missing(sprintf('Subscription "%s" was not found.', $input->subscriptionId));

        if ($existing->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.version_conflict',
                detail: sprintf('Subscription "%s" expected version %d, found %d.', $existing->id, $input->expectedVersion, $existing->version),
            );
        }

        $gatewayResult = $this->subscriptions->updateSubscription(
            companyId: $companyId,
            subscriptionId: $existing->id,
            operation: $input->operation,
            planCode: $input->planCode,
            billingCycle: $input->billingCycle,
        );

        $updated = $existing->applyAction(
            action: $input->operation,
            planCode: $gatewayResult['plan_code'],
            billingCycle: $gatewayResult['billing_cycle'],
        );

        $merged = new ClientSubscription(
            id: $updated->id,
            companyId: $updated->companyId,
            customerRef: $updated->customerRef,
            planCode: $gatewayResult['plan_code'],
            status: $gatewayResult['status'],
            billingCycle: $gatewayResult['billing_cycle'],
            amountMinor: $gatewayResult['amount_minor'] > 0 ? $gatewayResult['amount_minor'] : $updated->amountMinor,
            currency: $gatewayResult['currency'],
            nextBillingDate: $gatewayResult['next_billing_date'],
            commerzSubscriptionRef: $gatewayResult['commerz_subscription_ref'],
            version: $updated->version,
        );

        $saved = $this->orders->saveSubscriptionWithVersion($merged, $input->expectedVersion);

        if ($this->outbox !== null) {
            $_receipt = $this->outbox->publishDomainEvent(
                event: new CommercialDocumentPostedEvent(
                    accountId: $ctx->accountId->value,
                    companyId: $companyId,
                    documentKind: 'subscription',
                    documentId: $saved->id,
                    documentNumber: $saved->planCode,
                    orderId: $saved->id,
                    quoteId: null,
                    dealId: null,
                    shipmentTaxDate: $saved->nextBillingDate,
                    totalNetMinor: $saved->amountMinor,
                    totalVatMinor: 0,
                    totalGrossMinor: $saved->amountMinor,
                    currency: $saved->currency,
                ),
                ctx: $ctx,
                eventTypeOverride: 'commerce.subscription.updated.v1',
                revision: $saved->version,
            );
        }

        return new UpdateCustomerSubscriptionOutput(
            subscriptionId: $saved->id,
            status: $saved->status,
            planCode: $saved->planCode,
            billingCycle: $saved->billingCycle,
            amountMinor: $saved->amountMinor,
            currency: $saved->currency,
            newVersion: $saved->version,
        );
    }
}
