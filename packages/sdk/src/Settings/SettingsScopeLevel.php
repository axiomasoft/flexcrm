<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Settings;

/**
 * Seven-level settings cascade (`ADR-N13`), ordered from the most general (1) to the most specific (7):
 * `SYSTEM -> PLAN_APP -> ACCOUNT -> COMPANY -> DEPARTMENT -> ACTIVE_ROLE -> USER`.
 */
enum SettingsScopeLevel: int
{
    case SYSTEM = 1;
    case PLAN_APP = 2;
    case ACCOUNT = 3;
    case COMPANY = 4;
    case DEPARTMENT = 5;
    case ACTIVE_ROLE = 6;
    case USER = 7;

    /**
     * Whether this level is more general (closer to `SYSTEM`) than $other.
     */
    #[\NoDiscard]
    public function isHigherThan(self $other): bool
    {
        return $this->value < $other->value;
    }
}
