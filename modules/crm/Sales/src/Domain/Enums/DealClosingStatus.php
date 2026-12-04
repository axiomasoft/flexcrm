<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Enums;

/**
 * Canonical deal lifecycle status including two-phase closing approval (`closing_approval_pending -> won`).
 */
enum DealClosingStatus: string
{
    case Open = 'open';
    case ClosingApprovalPending = 'closing_approval_pending';
    case Won = 'won';
    case Lost = 'lost';

    #[\NoDiscard]
    public function isClosed(): bool
    {
        return $this === self::Won || $this === self::Lost;
    }

    #[\NoDiscard]
    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Open => in_array($target, [self::Open, self::ClosingApprovalPending, self::Lost], true),
            self::ClosingApprovalPending => in_array($target, [self::Won, self::Open, self::Lost], true),
            self::Won, self::Lost => $target === self::Open,
        };
    }
}
