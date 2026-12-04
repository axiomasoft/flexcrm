<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\ValueObjects;

enum AppLifecycleState: string
{
    case Available = 'available';
    case ProvisioningSeed = 'provisioning_seed';
    case Active = 'active';
    case GraceOverQuota = 'grace_over_quota';
    case SuspendedReadonly = 'suspended_readonly';
    case OffboardingExport = 'offboarding_export';
    case ArchivedPendingPurge = 'archived_pending_purge';
    case Purged = 'purged';

    #[\NoDiscard]
    public function allowsRead(): bool
    {
        return match ($this) {
            self::Active, self::GraceOverQuota, self::SuspendedReadonly => true,
            default => false,
        };
    }

    #[\NoDiscard]
    public function allowsWrite(): bool
    {
        return match ($this) {
            self::Active, self::GraceOverQuota => true,
            default => false,
        };
    }

    #[\NoDiscard]
    public function canTransitionTo(self $target): bool
    {
        if ($this === $target) {
            return true;
        }

        return match ($this) {
            self::Available => $target === self::ProvisioningSeed,
            self::ProvisioningSeed => $target === self::Active,
            self::Active => in_array($target, [self::GraceOverQuota, self::SuspendedReadonly], true),
            self::GraceOverQuota => in_array($target, [self::Active, self::SuspendedReadonly], true),
            self::SuspendedReadonly => in_array($target, [self::Active, self::OffboardingExport], true),
            self::OffboardingExport => $target === self::ArchivedPendingPurge,
            self::ArchivedPendingPurge => $target === self::Purged,
            self::Purged => false,
        };
    }
}
