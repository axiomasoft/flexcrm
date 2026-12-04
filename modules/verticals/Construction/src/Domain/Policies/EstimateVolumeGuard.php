<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Policies;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Verticals\Construction\Domain\Entities\EstimateItem;

/**
 * Enforces estimate volume ceiling (`closed_quantity_cumul + requested <= quantity`)
 * using exact arbitrary-precision decimals (`Brick\Math\BigDecimal`, strictly zero float).
 */
final readonly class EstimateVolumeGuard
{
    /** @var list<string> */
    public const array HIDDEN_INTERNAL_COST_FIELDS = [
        'internal_cost_cap_minor',
        'internal_margin_minor',
        'internal_unit_cost_minor',
    ];

    /** @var list<string> */
    public const array INTERNAL_COST_VISIBLE_PRESETS = [
        'construction.pto_engineer',
        'construction.project_director',
    ];

    private const string FIXED6_PATTERN = '/\A[0-9]{1,12}\.[0-9]{6}\z/';

    /**
     * Resolves whether internal cost/margin FLS fields must be hidden server-side (`ADR-N19`).
     * Fails closed when no verified privileged preset is resolved.
     */
    #[\NoDiscard]
    public static function shouldHideInternalCosts(bool $isExternalOnly, ?string $rolePresetKey): bool
    {
        if ($isExternalOnly || $rolePresetKey === null) {
            return true;
        }

        return ! in_array($rolePresetKey, self::INTERNAL_COST_VISIBLE_PRESETS, true);
    }

    public function assertCanClose(EstimateItem $item, string $requestedQtyFixed6): void
    {
        if (preg_match(self::FIXED6_PATTERN, $requestedQtyFixed6) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_quantity_fixed6',
                detail: sprintf('Requested quantity "%s" must match numeric(18,6) format.', $requestedQtyFixed6),
                context: ['estimate_item_id' => $item->id],
            );
        }

        try {
            $requested = BigDecimal::of($requestedQtyFixed6)->toScale(6, RoundingMode::Unnecessary);
            $totalLimit = BigDecimal::of($item->quantityFixed6)->toScale(6, RoundingMode::Unnecessary);
            $closedCumul = BigDecimal::of($item->closedQuantityCumulFixed6)->toScale(6, RoundingMode::Unnecessary);
        } catch (MathException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_quantity_fixed6',
                detail: 'Failed exact decimal quantity parsing: '.$e->getMessage(),
                context: ['estimate_item_id' => $item->id],
                previous: $e,
            );
        }

        if ($requested->isNegativeOrZero()) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.non_positive_quantity',
                detail: 'Requested KS-2 quantity must be strictly positive.',
                context: ['estimate_item_id' => $item->id],
            );
        }

        $remaining = $totalLimit->minus($closedCumul);
        if ($requested->isGreaterThan($remaining)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.estimate_volume_exceeded',
                detail: sprintf(
                    'Requested quantity %s exceeds remaining estimate headroom %s for item "%s" (%s).',
                    (string) $requested,
                    (string) $remaining,
                    $item->normativeCode,
                    $item->id,
                ),
                context: [
                    'estimate_item_id' => $item->id,
                    'normative_code' => $item->normativeCode,
                    'requested_quantity' => (string) $requested,
                    'remaining_quantity' => (string) $remaining,
                ],
            );
        }
    }

    /**
     * Returns updated cumulative closed quantity in canonical `numeric(18,6)` string form.
     */
    #[\NoDiscard]
    public function addClosedQuantity(EstimateItem $item, string $requestedQtyFixed6): string
    {
        $this->assertCanClose($item, $requestedQtyFixed6);

        $updated = BigDecimal::of($item->closedQuantityCumulFixed6)
            ->toScale(6, RoundingMode::Unnecessary)
            ->plus(BigDecimal::of($requestedQtyFixed6)->toScale(6, RoundingMode::Unnecessary))
            ->toScale(6, RoundingMode::Unnecessary);

        return (string) $updated;
    }
}
