<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`billing.<snake_reason>`).
 * Replaces `BillingAdmissionDeniedException`.
 */
final class BillingProblems
{
    public static function paymentProviderUnconfigured(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'billing.payment_provider_unconfigured',
            detail: 'Payment processing is not configured.',
            retryable: false,
            httpStatusOverride: 501,
        );
    }

    public static function admissionDenied(string $detail = 'Financial admission denied.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::EntitlementRequired,
            errorCode: 'billing.admission_denied',
            detail: $detail,
            httpStatusOverride: 403,
            legacyCode: 'billing_admission_denied',
        );
    }
}
