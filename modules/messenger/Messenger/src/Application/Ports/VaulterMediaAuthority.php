<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

use FlexChassis\Kernel\Scope\ScopeContext;

interface VaulterMediaAuthority
{
    /** Acknowledge a clean scan for this immutable pointer and operation, idempotently. */
    public function acceptClean(MessengerAccess $access, string $operationId, string $pointer, string $definitions): void;

    /** Quarantine this immutable pointer under the same operation ID, idempotently. */
    public function quarantine(MessengerAccess $access, string $operationId, string $pointer): void;

    /** Require online authorization and current clean state for this immutable pointer. */
    public function authorizeDownload(MessengerAccess $access, string $pointer): void;

    /** @return resource A readable stream for a clean worker-scoped object. */
    public function openVoice(ScopeContext $workerScope, string $pointer): mixed;
}
