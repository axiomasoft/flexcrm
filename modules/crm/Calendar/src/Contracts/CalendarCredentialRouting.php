<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;

interface CalendarCredentialRouting
{
    /** Register a routing hint at transaction level zero before persisting the credential. */
    public function booking(string $token, ScopeContext $scope): void;

    public function dav(string $password, ScopeContext $scope): void;
}
