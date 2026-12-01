<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Domain;

use FlexChassis\Wire\WireError;

final class UnknownReconcileGuard
{
    public const UNKNOWN = 'unknown_reconcile';
    public const CONFIRMED = 'reconciled_confirmed';
    public const NOT_FOUND = 'reconciled_not_found';

    public static function assertDispatchable(string $state, bool $attemptExists): void
    {
        if ($state !== 'authorized' || $attemptExists) {
            throw new WireError('submission_already_claimed', 409, 'The submission can only be reconciled.');
        }
    }

    public static function afterSend(?int $httpStatus, bool $transportFailed): string
    {
        return !$transportFailed && $httpStatus !== null && $httpStatus >= 200 && $httpStatus < 300
            ? 'sent' : self::UNKNOWN;
    }

    public static function fromProviderStatus(string $status): string
    {
        return match ($status) {
            'confirmed' => self::CONFIRMED,
            'not_found' => self::NOT_FOUND,
            default => self::UNKNOWN,
        };
    }
}
