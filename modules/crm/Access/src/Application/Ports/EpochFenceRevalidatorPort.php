<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Ports;

use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;

interface EpochFenceRevalidatorPort
{
    public function revalidate(PreparedAuthorization $auth, object $db, bool $wire = false): void;
}
