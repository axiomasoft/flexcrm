<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\StorageGauge\Actions;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;

final readonly class ResolveStorageLimitAction
{
    public function __construct(private ?TariffGatePort $tariffs = null) {}

    public function execute(string $accountId): ?string
    {
        if ($this->tariffs === null) {
            throw new UploadRefusal('storage_quota_unavailable', 503, true);
        }
        $limit = $this->tariffs->limitFor($accountId, 'storage.gb.max');
        if ($limit !== null && preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $limit) !== 1) {
            throw new UploadRefusal('storage_quota_unavailable', 503, true);
        }

        return $limit;
    }
}
