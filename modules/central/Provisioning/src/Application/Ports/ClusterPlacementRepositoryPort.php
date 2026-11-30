<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;

interface ClusterPlacementRepositoryPort
{
    public function renewLease(ProvisioningSaga $saga): void;

    /** @param array<string, mixed> $changes */
    public function advanceSaga(ProvisioningSaga $saga, SagaState $next, array $changes = []): bool;

    /** @param array<string, mixed> $payload */
    public function savePayload(ProvisioningSaga $saga, array $payload): void;

    public function verifiedRecoveryGeneration(?string $expected = null): string;

    public function preferredClusterId(?string $regionHint): ?string;

    public function databaseNameFor(ProvisioningSaga $saga, ProvisionAccountCommand $command): string;

    public function claimClusterCapacity(
        ProvisioningSaga $saga,
        ProvisionAccountCommand $command,
        string $generation,
        ?string $preferredClusterId,
        string $databaseName,
    ): bool;

    public function findResource(ProvisioningSaga $saga): ?object;

    public function findReadyTemplate(string $templateId, int $version): ?object;

    public function assertDropFence(ProvisioningSaga $saga, ?object $resource, bool $requireDeleting = false): object;

    /** @param array<string, mixed> $payload */
    public function beginPhysicalDrop(ProvisioningSaga $saga, object $resource, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function completeRetryCleanup(ProvisioningSaga $saga, object $resource, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function completeCompensation(ProvisioningSaga $saga, ?object $resource, array $payload): void;

    public function routeRef(string $clusterId, string $kind): string;

    public function activateAccount(ProvisioningSaga $saga, object $resource, string $directRef, string $poolerRef): bool;

    public function inOpenTransaction(): bool;
}
