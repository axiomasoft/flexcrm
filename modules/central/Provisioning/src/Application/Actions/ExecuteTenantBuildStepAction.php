<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantDatabaseProvisionerPort;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeedingPort;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use RuntimeException;
use Throwable;

final readonly class ExecuteTenantBuildStepAction
{
    public function __construct(
        private ClusterPlacementRepositoryPort $placements,
        private TenantDatabaseProvisionerPort $provisioner,
        private EntitlementSeedingPort $entitlements,
    ) {}

    public function __invoke(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        return $this->execute($saga, $command);
    }

    public function execute(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        $resource = $this->placements->findResource($saga);
        if ($resource === null || $resource->status !== 'provisioning' || $resource->capacity_released) {
            throw new RuntimeException('Saga placement is unavailable.');
        }
        $this->placements->verifiedRecoveryGeneration($resource->recovery_generation);

        $template = null;
        if ($saga->state === SagaState::DbCloning) {
            $template = $this->placements->findReadyTemplate($resource->signup_template_id, (int) $resource->template_version);
        }

        $payload = $saga->payload;
        try {
            $next = $this->provisioner->executeBuildPhase(
                $saga,
                $resource,
                $command,
                $payload,
                $template,
                function (array $updated) use ($saga): void {
                    $this->placements->savePayload($saga, $updated);
                },
                function () use ($saga): void {
                    $this->placements->renewLease($saga);
                },
                fn (): array => $this->entitlements->snapshot($command, $saga->accountId),
            );
        } catch (Throwable $failure) {
            // Keep the last persisted physical evidence, including an OID recorded immediately after CREATE.
            return $this->placements->advanceSaga($saga, $saga->cleanupState(), [
                'last_error_code' => $failure instanceof ProvisioningProblem ? $failure->errorCode : match ($saga->state) {
                    SagaState::DbCloning => 'database_clone_failed',
                    SagaState::PostCloneHardened => 'tenant_seed_failed',
                    SagaState::Verified => 'account_activation_failed',
                    default => 'tenant_verification_failed',
                },
            ]);
        }

        unset($payload['backend']);

        return $this->placements->advanceSaga($saga, $next, [
            'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
    }
}
