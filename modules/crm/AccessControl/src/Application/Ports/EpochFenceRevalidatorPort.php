<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;

interface EpochFenceRevalidatorPort
{
    public function revalidate(PreparedAuthorization $auth, object $db, bool $wire = false): void;
}
