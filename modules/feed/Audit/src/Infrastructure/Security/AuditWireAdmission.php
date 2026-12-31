<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Wire\Server\AuthorizerInterface;
use FlexCMS\Wire\Server\EpochFenceReaderInterface;
use FlexCMS\Wire\Server\WireCall;

interface AuditWireAdmission extends AuthorizerInterface, EpochFenceReaderInterface
{
    /** Resolve the verified recipient tenant binding and active-role scope; authorization admits audit append. */
    public function scopeFor(WireCall $call): ScopeContext;
}
