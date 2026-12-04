<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Customer B2B subscription (`commerce.subscriptions`) managed via `CommerzSubscriptionGateway`.
 */
final readonly class ClientSubscription
{
    public const array ALLOWED_STATUSES = ['active', 'paused', 'cancelled', 'past_due'];

    public const array ALLOWED_CYCLES = ['monthly', 'quarterly', 'annual'];

    public function __construct(
        public string $id,
        public string $companyId,
        public string $customerRef,
        public string $planCode,
        public string $status,
        public string $billingCycle,
        public int $amountMinor,
        public string $currency,
        public string $nextBillingDate,
        public ?string $commerzSubscriptionRef = null,
        public int $version = 1,
    ) {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: sprintf('Unsupported subscription status "%s".', $status),
            );
        }

        if (! in_array($billingCycle, self::ALLOWED_CYCLES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: sprintf('Unsupported subscription billing cycle "%s".', $billingCycle),
            );
        }

        if ($amountMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Subscription amountMinor must be >= 0.',
            );
        }
    }

    #[\NoDiscard]
    public function applyAction(string $action, ?string $planCode = null, ?string $billingCycle = null): self
    {
        $nextStatus = match ($action) {
            'pause' => 'paused',
            'resume', 'upgrade', 'renew' => 'active',
            'cancel' => 'cancelled',
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: sprintf('Unsupported subscription operation "%s".', $action),
            ),
        };

        return new self(
            id: $this->id,
            companyId: $this->companyId,
            customerRef: $this->customerRef,
            planCode: $planCode ?? $this->planCode,
            status: $nextStatus,
            billingCycle: $billingCycle ?? $this->billingCycle,
            amountMinor: $this->amountMinor,
            currency: $this->currency,
            nextBillingDate: $this->nextBillingDate,
            commerzSubscriptionRef: $this->commerzSubscriptionRef,
            version: $this->version + 1,
        );
    }
}
