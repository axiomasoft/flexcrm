<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

interface RevocationNotifierPort
{
    public function scheduleAfterCommit(string $key, int $epoch): void;

    public function syncEpoch(string $key, int $epoch): void;
}
