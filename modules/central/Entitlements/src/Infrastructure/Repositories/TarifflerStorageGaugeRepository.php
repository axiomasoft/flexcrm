<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Ports\StorageGaugeRepository;
use FlexCrm\Modules\Entitlements\Application\Quotas\StorageSampleBatch;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerStorageGaugeRecorder;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use Tariffler\Core\Data\Ref;

final readonly class TarifflerStorageGaugeRepository implements StorageGaugeRepository
{
    public function __construct(
        private CentralDatabase $database,
        private SnapshotAuthorityGrants $grants,
        private TarifflerStorageGaugeRecorder $recorder,
    ) {}

    public function record(StorageSampleBatch $batch, DeadlineClock $deadline): bool
    {
        $db = $this->database->verifiedControlPlane();
        $grant = $this->grants->forAccount($db, $batch->accountId, $batch->operationId);

        return $this->recorder->recordBatch(new Ref('tariffler', 'space', $grant->spaceId), $batch, $deadline);
    }
}
