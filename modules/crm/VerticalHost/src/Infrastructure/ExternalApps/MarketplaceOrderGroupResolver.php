<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;

/**
 * Resolves Commerz OrderGroup isolation between 1st-party sibling (`OrderGroup #1`)
 * and verified partner external applications (`OrderGroup #2..N`).
 */
final readonly class MarketplaceOrderGroupResolver
{
    public const int FIRST_PARTY_ORDER_GROUP = 1;
    public const int PARTNER_ORDER_GROUP_MIN = 2;
    public const int PARTNER_ORDER_GROUP_SPAN = 9998;

    /**
     * @return array{
     *   order_group_number: int,
     *   order_group_code: string,
     *   trust_tier: string,
     *   partner_commission_bps: int,
     *   co_terming_enabled: bool,
     *   unified_invoice: bool,
     *   billing_seam: string
     * }
     */
    #[\NoDiscard]
    public function resolveForApp(InstalledApp $app, ?int $assignedPartnerOrderGroup = null): array
    {
        return $this->resolve(
            trustTier: $app->trustTier,
            appCode: $app->appCode->value,
            assignedPartnerOrderGroup: $assignedPartnerOrderGroup,
        );
    }

    /**
     * @return array{
     *   order_group_number: int,
     *   order_group_code: string,
     *   trust_tier: string,
     *   partner_commission_bps: int,
     *   co_terming_enabled: bool,
     *   unified_invoice: bool,
     *   billing_seam: string
     * }
     */
    #[\NoDiscard]
    public function resolve(
        string $trustTier,
        string $appCode,
        ?int $assignedPartnerOrderGroup = null,
        int $partnerCommissionBps = 0,
    ): array {
        if ($trustTier === 'first_party_native' || $trustTier === 'first_party_sibling') {
            return [
                'order_group_number' => self::FIRST_PARTY_ORDER_GROUP,
                'order_group_code' => 'order_group_1',
                'trust_tier' => $trustTier,
                'partner_commission_bps' => 0,
                'co_terming_enabled' => true,
                'unified_invoice' => true,
                'billing_seam' => 'commerz_unified_order_group_1',
            ];
        }

        if ($trustTier === 'verified_partner') {
            if ($assignedPartnerOrderGroup !== null && $assignedPartnerOrderGroup < self::PARTNER_ORDER_GROUP_MIN) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'billing.invalid_partner_order_group',
                    detail: sprintf(
                        'Verified partner "%s" must use OrderGroup >= %d (got %d).',
                        $appCode,
                        self::PARTNER_ORDER_GROUP_MIN,
                        $assignedPartnerOrderGroup,
                    ),
                    context: ['app_code' => $appCode, 'order_group_number' => $assignedPartnerOrderGroup],
                );
            }

            if ($partnerCommissionBps < 0 || $partnerCommissionBps > 10000) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'billing.invalid_partner_commission_bps',
                    detail: 'partner_commission_bps must be between 0 and 10000.',
                );
            }

            $groupNumber = $assignedPartnerOrderGroup ?? $this->deterministicPartnerGroup($appCode);

            return [
                'order_group_number' => $groupNumber,
                'order_group_code' => 'order_group_'.$groupNumber,
                'trust_tier' => $trustTier,
                'partner_commission_bps' => $partnerCommissionBps,
                'co_terming_enabled' => false,
                'unified_invoice' => false,
                'billing_seam' => 'commerz_marketplace_partner_split',
            ];
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'vertical_host.unknown_trust_tier',
            detail: sprintf('Unsupported trust_tier "%s" for OrderGroup resolution.', $trustTier),
            context: ['trust_tier' => $trustTier, 'app_code' => $appCode],
        );
    }

    private function deterministicPartnerGroup(string $appCode): int
    {
        $hash = hash('sha256', $appCode);
        $offset = (int) hexdec(substr($hash, 0, 8)) % self::PARTNER_ORDER_GROUP_SPAN;

        return self::PARTNER_ORDER_GROUP_MIN + $offset;
    }
}
