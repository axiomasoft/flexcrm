<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Ports;

interface RevocationNotifier
{
    public function scheduleAfterCommit(string $key, int $epoch): void;

    public function syncEpoch(string $key, int $epoch): void;
}
