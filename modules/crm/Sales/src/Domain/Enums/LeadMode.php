<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Enums;

/**
 * Pipeline lead requirement mode (`sales.pipeline.lead_mode`).
 */
enum LeadMode: string
{
    case Disabled = 'disabled';
    case Optional = 'optional';
    case Mandatory = 'mandatory';

    #[\NoDiscard]
    public function allowsDirectDealCreation(): bool
    {
        return $this !== self::Mandatory;
    }

    #[\NoDiscard]
    public function requiresLeadConversionForDeal(): bool
    {
        return $this === self::Mandatory;
    }

    #[\NoDiscard]
    public function defaultQualificationTarget(): string
    {
        return $this === self::Disabled ? 'deal' : 'lead';
    }
}
