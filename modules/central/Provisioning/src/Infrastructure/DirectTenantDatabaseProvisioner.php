<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexCrm\Modules\Provisioning\Application\Ports\TenantDatabaseProvisionerPort;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use PDO;
use RuntimeException;

final readonly class DirectTenantDatabaseProvisioner implements TenantDatabaseProvisionerPort
{
    public function __construct(
        private TenantDatabaseCloner $databases,
        private TenantInitialSeeder $seeder,
        private PostCloneVerifier $verifier,
    ) {}

    public function executeBuildPhase(
        ProvisioningSaga $saga,
        object $resource,
        ProvisionAccountCommand $command,
        array &$payload,
        ?object $template,
        callable $onPayloadUpdated,
        callable $onHeartbeat,
        callable $fetchSnapshot,
    ): SagaState {
        $management = $this->databases->management($resource->cluster_id);
        $payload['cluster_system_id'] = $this->assertPhysicalCluster($management, $saga);
        $this->assertPriorBackendStopped($management, $saga);

        $pdo = match ($saga->state) {
            SagaState::DbCloning => $management,
            SagaState::PostCloneHardened => $this->databases->tenant($resource, 'maintenance'),
            SagaState::Seeded => $this->databases->tenant($resource, 'runtime'),
            default => throw new RuntimeException('Unexpected tenant build step.'),
        };
        $payload['backend'] = $this->databases->backend($pdo);
        $onPayloadUpdated($payload);
        $onHeartbeat();

        return match ($saga->state) {
            SagaState::DbCloning => $this->runClone($pdo, $resource, $command, $template, $payload, $onPayloadUpdated, $onHeartbeat),
            SagaState::PostCloneHardened => $this->runSeed($pdo, $resource, $command, $payload, $onPayloadUpdated, $onHeartbeat, $fetchSnapshot),
            SagaState::Seeded => $this->runVerify($pdo, $resource),
            default => throw new RuntimeException('Unexpected tenant build step.'),
        };
    }

    public function dropUnactivatedDatabase(
        object $account,
        object $resource,
        ProvisioningSaga $saga,
        array &$payload,
        callable $onBeginDrop,
        callable $assertDropFence,
    ): void {
        $management = $this->databases->management($resource->cluster_id);
        $payload['cluster_system_id'] = $this->assertPhysicalCluster($management, $saga);
        $this->assertPriorBackendStopped($management, $saga);
        $payload['backend'] = $this->databases->backend($management);
        $onBeginDrop($payload);

        $this->databases->dropUnactivated(
            $management,
            $account,
            $resource,
            $payload['database_oid'] ?? null,
            $payload['template_marker'] ?? [],
            $assertDropFence(...),
        );
    }

    public function assertPhysicalClusterMatches(string $clusterId, ProvisioningSaga $saga): void
    {
        $this->assertPhysicalCluster($this->databases->management($clusterId), $saga);
    }

    /** @param array<string, mixed> $payload */
    private function runClone(
        PDO $pdo,
        object $resource,
        ProvisionAccountCommand $command,
        ?object $template,
        array &$payload,
        callable $onPayloadUpdated,
        callable $onHeartbeat,
    ): SagaState {
        if (isset($payload['template_marker'])) {
            throw new RuntimeException('Interrupted clone must reconcile through clean-room compensation.');
        }
        if ($template === null) {
            throw new RuntimeException('Qualified template is unavailable.');
        }
        $this->databases->clone(
            $pdo,
            $resource,
            $template,
            static function (array $marker) use (&$payload, $onPayloadUpdated): void {
                $payload['template_marker'] = $marker;
                $onPayloadUpdated($payload);
            },
            static function (string $oid) use (&$payload, $onPayloadUpdated): void {
                $payload['database_oid'] = $oid;
                $onPayloadUpdated($payload);
            },
            $onHeartbeat(...),
            isSimResource: $command->isSimResource,
        );

        return SagaState::PostCloneHardened;
    }

    /** @param array<string, mixed> $payload */
    private function runSeed(
        PDO $pdo,
        object $resource,
        ProvisionAccountCommand $command,
        array &$payload,
        callable $onPayloadUpdated,
        callable $onHeartbeat,
        callable $fetchSnapshot,
    ): SagaState {
        if (isset($payload['seed_started'])) {
            throw new RuntimeException('Interrupted seed requires a fresh clone.');
        }
        $snapshot = $fetchSnapshot();
        $payload['seed_started'] = true;
        $onPayloadUpdated($payload);
        $onHeartbeat();
        $payload['primary_company_id'] = $this->seeder->seed($pdo, $resource, $command, $payload['owner'], $snapshot);

        return SagaState::Seeded;
    }

    private function runVerify(PDO $runtime, object $resource): SagaState
    {
        $this->verifier->verify($runtime, $resource);

        return SagaState::Verified;
    }

    private function assertPhysicalCluster(PDO $management, ProvisioningSaga $saga): string
    {
        $identity = $this->databases->systemIdentifier($management);
        $original = $saga->payload['cluster_system_id'] ?? $identity;
        if ($original !== $identity) {
            throw new RuntimeException('The provisioning operation is routed to a different PostgreSQL cluster.');
        }

        return $identity;
    }

    private function assertPriorBackendStopped(PDO $management, ProvisioningSaga $saga): void
    {
        if (isset($saga->payload['backend']) && $this->databases->backendIsActive($management, $saga->payload['backend'])) {
            throw new RuntimeException('A prior direct database backend still owns the physical operation.');
        }
    }
}
