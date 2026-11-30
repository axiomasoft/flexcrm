<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Domain;

enum SagaState: string
{
    case Received = 'RECEIVED';
    case QuotaReserved = 'QUOTA_RESERVED';
    case ClusterSelected = 'CLUSTER_SELECTED';
    case DbCloning = 'DB_CLONING';
    case PostCloneHardened = 'POST_CLONE_HARDENED';
    case Seeded = 'SEEDED';
    case Verified = 'VERIFIED';
    case Activated = 'ACTIVATED';
    case Completed = 'COMPLETED';
    case RetryCleanup = 'RETRY_CLEANUP';
    case Compensating = 'COMPENSATING';
    case FailedCompensated = 'FAILED_COMPENSATED';

    public function allows(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Received => [self::QuotaReserved, self::Compensating],
            self::QuotaReserved => [self::ClusterSelected, self::Compensating],
            self::ClusterSelected => [self::DbCloning, self::Compensating],
            self::DbCloning => [self::PostCloneHardened, self::RetryCleanup, self::Compensating],
            self::PostCloneHardened => [self::Seeded, self::RetryCleanup, self::Compensating],
            self::Seeded => [self::Verified, self::RetryCleanup, self::Compensating],
            self::Verified => [self::Activated, self::RetryCleanup, self::Compensating],
            self::Activated => [self::Completed],
            self::RetryCleanup => [self::DbCloning],
            self::Compensating => [self::FailedCompensated],
            self::Completed, self::FailedCompensated => [],
        }, true);
    }

    public function terminal(): bool
    {
        return $this === self::Completed || $this === self::FailedCompensated;
    }
}
