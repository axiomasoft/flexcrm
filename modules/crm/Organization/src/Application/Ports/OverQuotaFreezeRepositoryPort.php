<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface OverQuotaFreezeRepositoryPort
{
    public function assertWorkerRole(): void;

    public function lockCurrentPolicyEpoch(string $accountId): ?int;

    public function freezeCompanies(string $limit): int;

    /**
     * Freezes excess seats and returns every frozen user UUID for cache invalidation.
     *
     * @param  list<string>  $administratorIds
     * @return list<string>
     */
    public function freezeSeats(string $limit, array $administratorIds): array;

    /**
     * @param  list<string>  $modules
     */
    public function freezeModules(array $modules): int;
}
