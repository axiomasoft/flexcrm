<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use Brick\Math\BigInteger;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use FlexCrm\Modules\Entitlements\Domain\Entities\CatalogComponent;
use InvalidArgumentException;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

/**
 * Live Tariffler SPI `FeatureEvaluator` for FlexCRM Modular Tariff Catalog v2 (`ADR-N20`, `ADR-N39`).
 *
 * Strictly zero-float (`Brick\Math\BigInteger`), enforces `OverridePolicy` (`Forbidden`, `NarrowOnly`, `Allowed`),
 * and fails closed when account/slot state is `suspended_unpaid`.
 */
final readonly class FlexCrmTarifflerFeatureEvaluator implements FeatureEvaluator
{
    public const string EVALUATOR_ID = 'flexcrm.modular_tariff_v2';
    public const string EVALUATOR_VERSION = '2.0';
    private const string CANONICAL_DECIMAL_PATTERN = '/\A(?:0|[1-9][0-9]{0,37})\z/';

    public function id(): string
    {
        return self::EVALUATOR_ID;
    }

    public function version(): string
    {
        return self::EVALUATOR_VERSION;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function validate(array $params, string $schemaVersion): void
    {
        if (!in_array($schemaVersion, ['1.0', '2.0'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported FlexCRM evaluator schema version "%s".', $schemaVersion));
        }

        ZeroFloatAssertion::assertNoFloatsRecursive($params);

        if (isset($params['slot_key'])) {
            if (!is_string($params['slot_key']) || preg_match(CatalogComponent::SLOT_KEY_PATTERN, $params['slot_key']) !== 1) {
                throw new InvalidArgumentException('Evaluator param slot_key violates canonical CF-12 slot taxonomy.');
            }
        }

        if (isset($params['licensing_mode'])) {
            if (!is_string($params['licensing_mode']) || !in_array($params['licensing_mode'], CatalogComponent::VALID_LICENSING_MODES, true)) {
                throw new InvalidArgumentException('Evaluator param licensing_mode is invalid.');
            }
        }

        if (array_key_exists('limit_minor', $params) && $params['limit_minor'] !== null) {
            if (!is_string($params['limit_minor']) || preg_match(self::CANONICAL_DECIMAL_PATTERN, $params['limit_minor']) !== 1) {
                throw new InvalidArgumentException('Evaluator param limit_minor must be null or a canonical non-negative decimal string.');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $overrides
     * @param array<string, mixed> $context
     */
    public function evaluate(PlanTermView $term, array $overrides, array $context): FeatureEvaluation
    {
        $poolState = $context['pool_state'] ?? null;
        $billingState = $context['billing_state'] ?? null;
        if (
            $poolState === AccountSeatPool::STATE_SUSPENDED_UNPAID
            || $billingState === AccountSeatPool::STATE_SUSPENDED_UNPAID
        ) {
            return new FeatureEvaluation(RuleState::Denied, null);
        }

        $state = $term->ruleState;
        $limitMinor = $term->limitMinor;

        foreach ($overrides as $override) {
            $action = $override['action'] ?? null;
            $value = $override['value'] ?? null;

            if ($action === OverrideAction::LocalBlock->value) {
                return new FeatureEvaluation(RuleState::Denied, null);
            }

            if ($term->overridePolicy === OverridePolicy::Forbidden) {
                continue;
            }

            if ($action === OverrideAction::NarrowLimit->value && $term->kind !== FeatureKind::Boolean) {
                $candidateLimit = self::extractDecimalLimit($value);
                if ($candidateLimit === null) {
                    continue;
                }

                if ($state === RuleState::Unlimited) {
                    $state = RuleState::Limited;
                    $limitMinor = $candidateLimit;
                } elseif ($state === RuleState::Limited && $limitMinor !== null) {
                    $current = BigInteger::of($limitMinor);
                    $incoming = BigInteger::of($candidateLimit);
                    if ($incoming->isLessThan($current)) {
                        $limitMinor = (string) $incoming;
                    }
                }
            } elseif ($action === OverrideAction::ReplaceRule->value && $term->overridePolicy === OverridePolicy::Allowed) {
                if (is_array($value) && is_string($value['rule_state'] ?? null)) {
                    $nextState = RuleState::tryFrom($value['rule_state']);
                    if ($nextState !== null) {
                        $nextLimit = $nextState === RuleState::Limited
                            ? self::extractDecimalLimit($value['limit_minor'] ?? null)
                            : null;
                        if ($nextState !== RuleState::Limited || $nextLimit !== null) {
                            PlanTermView::validateKind($term->kind, $nextState);
                            $state = $nextState;
                            $limitMinor = $nextLimit;
                        }
                    }
                }
            }
        }

        return new FeatureEvaluation($state, $state === RuleState::Limited ? $limitMinor : null);
    }

    private static function extractDecimalLimit(mixed $value): ?string
    {
        if (is_int($value) && $value >= 0) {
            return (string) $value;
        }
        if (is_string($value) && preg_match(self::CANONICAL_DECIMAL_PATTERN, $value) === 1) {
            return $value;
        }
        if (is_array($value) && array_key_exists('limit_minor', $value)) {
            return self::extractDecimalLimit($value['limit_minor']);
        }

        return null;
    }
}
