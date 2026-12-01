<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain;

enum VerticalLifecyclePhase: string
{
    case NotInstalled = 'not_installed';
    case Enabling = 'enabling';
    case Enabled = 'enabled';
    case SuspendedGrace = 'suspended_grace';
    case DisabledReadonly = 'disabled_readonly';
    case Upgrading = 'upgrading';
    case Archiving = 'archiving';
    case Purged = 'purged';

    /** @return array{int, string}|null */
    public function accessProblem(bool $write): ?array
    {
        return match ($this) {
            self::Enabled => null,
            self::SuspendedGrace => $write ? [402, 'vertical_payment_required'] : null,
            self::Enabling, self::Upgrading, self::Archiving => [503, 'vertical_transitioning'],
            self::Purged => [410, 'vertical_purged'],
            self::NotInstalled, self::DisabledReadonly => [403, 'vertical_access_denied'],
        };
    }
}
