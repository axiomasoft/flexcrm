<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use FlexCrm\Modules\Entitlements\Application\Quotas\StorageSampleBatch;

interface StorageGaugeRepositoryPort
{
    /** Returns true when both active and legal-hold samples were exact replays. */
    public function record(StorageSampleBatch $batch, DeadlinePort $deadline): bool;
}
