<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCall;

interface AuditWireAdmission extends AuthorizerInterface, EpochFenceReaderInterface
{
    /** Resolve the verified recipient tenant binding and active-role scope; authorization admits audit append. */
    public function scopeFor(WireCall $call): ScopeContext;
}
