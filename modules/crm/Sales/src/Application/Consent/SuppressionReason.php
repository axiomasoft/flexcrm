<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Consent;

enum SuppressionReason: string
{
    case Unsubscribe = 'unsubscribe';
    case HardBounce = 'hard_bounce';
    case Complaint = 'complaint';

    public function liftMode(): string
    {
        return match ($this) {
            self::Unsubscribe => 'resubscribe',
            self::HardBounce, self::Complaint => 'manual_only',
        };
    }
}
