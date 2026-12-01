<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Revocation;

interface ControlPublisher
{
    public function publish(PermissionChanged $change): void;
}
