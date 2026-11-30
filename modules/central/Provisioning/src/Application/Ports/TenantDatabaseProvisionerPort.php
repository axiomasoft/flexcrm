<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;

interface TenantDatabaseProvisionerPort
{
    /**
     * Executes the physical DB step (`DbCloning`, `PostCloneHardened`, or `Seeded`),
     * updating `$payload` in place and invoking persistence/heartbeat callbacks.
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(array<string, mixed>): void  $onPayloadUpdated
     * @param  callable(): void  $onHeartbeat
     * @param  callable(): array{payload: string, key_id: string, signature: string, issued_at: string, expires_at: string, stale_until: string}  $fetchSnapshot
     */
    public function executeBuildPhase(
        ProvisioningSaga $saga,
        object $resource,
        ProvisionAccountCommand $command,
        array &$payload,
        ?object $template,
        callable $onPayloadUpdated,
        callable $onHeartbeat,
        callable $fetchSnapshot,
    ): SagaState;

    /**
     * Verifies physical cluster ownership, fences prior backends, records drop intent,
     * and drops an unactivated tenant database.
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(array<string, mixed>): void  $onBeginDrop
     * @param  callable(): void  $assertDropFence
     */
    public function dropUnactivatedDatabase(
        object $account,
        object $resource,
        ProvisioningSaga $saga,
        array &$payload,
        callable $onBeginDrop,
        callable $assertDropFence,
    ): void;

    public function assertPhysicalClusterMatches(string $clusterId, ProvisioningSaga $saga): void;
}
