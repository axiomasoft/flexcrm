<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority;

final class UnavailableVaulterMediaAuthority implements VaulterMediaAuthority
{
    public function acceptClean(MessengerAccess $access, string $operationId, string $pointer, string $definitions): never
    {
        $this->unavailable();
    }

    public function quarantine(MessengerAccess $access, string $operationId, string $pointer): never
    {
        $this->unavailable();
    }

    public function authorizeDownload(MessengerAccess $access, string $pointer): never
    {
        $this->unavailable();
    }

    public function openVoice(ScopeContext $workerScope, string $pointer): never
    {
        $this->unavailable();
    }

    private function unavailable(): never
    {
        throw new MessengerProblem(503, 'vaulter_media_authority_unavailable');
    }
}
