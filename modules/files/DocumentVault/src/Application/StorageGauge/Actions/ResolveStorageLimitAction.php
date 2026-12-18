<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\StorageGauge\Actions;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;

final readonly class ResolveStorageLimitAction
{
    public function __construct(private ?TariffGatePort $tariffs = null) {}

    public function execute(string $accountId, int $minimumEpoch = 1): ?string
    {
        if ($this->tariffs === null) {
            throw DocumentVaultProblems::fromCode('storage_quota_unavailable', 503, true);
        }
        try {
            $limit = $this->tariffs->limitFor($accountId, 'storage.gb.max', write: true, minimumEpoch: $minimumEpoch);
        } catch (\FlexChassis\Outbox\DirtySet\RuntimePoisonedException $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw DocumentVaultProblems::fromCode('storage_quota_unavailable', 503, true);
        }
        if ($limit !== null && preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $limit) !== 1) {
            throw DocumentVaultProblems::fromCode('storage_quota_unavailable', 503, true);
        }

        return $limit;
    }
}
