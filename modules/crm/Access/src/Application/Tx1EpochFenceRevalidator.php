<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application;

use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;

final readonly class Tx1EpochFenceRevalidator implements EpochFenceRevalidator
{
    public function __construct(private EpochFenceRevalidator $revalidator) {}

    public function revalidate(PreparedAuthorization $auth, object $db, bool $wire = false): void
    {
        $this->revalidator->revalidate($auth, $db, $wire);
    }
}
