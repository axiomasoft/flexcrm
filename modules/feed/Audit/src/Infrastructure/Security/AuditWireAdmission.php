<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use Flex\Kernel\Scope\ScopeContext;
use Flex\Wire\Server\AuthorizerInterface;
use Flex\Wire\Server\EpochFenceReaderInterface;
use Flex\Wire\Server\WireCall;

interface AuditWireAdmission extends AuthorizerInterface, EpochFenceReaderInterface
{
    /** Resolve the verified recipient tenant binding and active-role scope; authorization admits audit append. */
    public function scopeFor(WireCall $call): ScopeContext;
}
