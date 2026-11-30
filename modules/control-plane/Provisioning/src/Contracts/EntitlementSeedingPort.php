<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Contracts;

interface EntitlementSeedingPort
{
    /** Reserve idempotently by operation ID. */
    public function reserve(ProvisionAccountCommand $command, string $accountId): void;

    /** @return array{payload: string, key_id: string, signature: string, issued_at: string, expires_at: string, stale_until: string} */
    public function snapshot(ProvisionAccountCommand $command, string $accountId): array;

    /** Close the reservation by its original operation ID, including uncertain reservations. */
    public function release(string $operationId, string $accountId): void;
}
