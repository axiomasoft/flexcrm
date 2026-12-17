<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure;

use ControLLM\Tariffler\AiCreditsMeterDefinition;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;
use UnexpectedValueException;

final readonly class FlexCrmAiCreditsMeterDefinition implements MeterDefinition
{
    public function __construct(private AiCreditsMeterDefinition $credits) {}

    public function id(): string
    {
        return $this->credits->id();
    }

    public function version(): string
    {
        return $this->credits->version();
    }

    public function describe(): array
    {
        $description = $this->credits->describe();
        // The pinned ControLLM describes additive credits with the enum's wire value.
        $description['aggregation'] = match ($description['aggregation']) {
            MeterAggregation::Additive->value, MeterAggregation::Additive => MeterAggregation::Additive,
            default => throw new UnexpectedValueException('AI credits require additive aggregation.'),
        };

        return $description;
    }

    public function validate(array $fact): void
    {
        $this->credits->validate($fact);
    }

    public function estimate(array $upperBounds, array $params): string
    {
        return $this->credits->estimate($upperBounds, $params);
    }

    public function measure(array $confirmedBreakdown, array $params): string
    {
        return $this->credits->measure($confirmedBreakdown, $params);
    }
}
