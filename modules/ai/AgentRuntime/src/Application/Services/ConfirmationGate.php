<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexCrm\Modules\AgentRuntime\Application\Ports\ConfirmationStore;
use FlexCrm\Modules\AgentRuntime\Contracts\{RuntimeFailure, ToolCommand, ToolHandler, ToolRisk};
use FlexCrm\Modules\AgentRuntime\Domain\{SealedPayload, ToolPreview};
use Illuminate\Support\Str;
use stdClass;

final readonly class ConfirmationGate
{
    public function __construct(
        private ConfirmationStore $store,
        private ArgumentsFingerprint $fingerprints,
        private TenantPayloadCipher $cipher,
    ) {}

    public function required(ToolCommand $command): bool
    {
        $tool = $command->tool;

        return $command->target->records > 5 || $tool->confirmationRequired || $tool->risk->crossesTrustBoundary()
            || $tool->risk === ToolRisk::MutateReversible;
    }

    /** @return array<string, mixed> */
    public function prepare(ToolCommand $command, ToolHandler $handler): array
    {
        $this->fingerprints->assertKey($command->operationId);
        $run = $command->run;
        $scope = $run->initiator;
        $id = (string) Str::uuid7();
        $version = $handler->version($command);
        if ($version < 0) {
            throw new RuntimeFailure(409, 'occ_version_drift');
        }
        $fingerprint = $this->fingerprints->of($run, $command->tool, $command->arguments);
        $sealed = $this->cipher->seal($scope, 'preview', $id.'|'.$fingerprint,
            json_encode($command->arguments, JSON_THROW_ON_ERROR));
        $preview = $this->store->prepare($scope, new ToolPreview(
            $id, $run->runId, $run->sessionId, $command->tool->name, $command->tool->contractHash,
            $command->tool->capability, $command->operationId, $fingerprint, $command->target, $version,
            $scope->actor(), $scope->role(), $scope->policyEpoch, $scope->tariffEpoch, $sealed->encode(),
        ));

        return ['structuredContent' => [
            'status' => $preview->status,
            'preview_id' => $preview->id,
            'tool' => $preview->tool,
            'args_fingerprint' => $preview->fingerprint,
            'expected_entity_version' => $preview->expectedVersion,
            'ttl_seconds' => 300,
        ]];
    }

    public function arguments(ToolPreview $preview, ToolCommand $command): stdClass
    {
        $plain = $this->cipher->open($command->run->initiator, 'preview', $preview->id.'|'.$preview->fingerprint,
            SealedPayload::decode($preview->sealed));

        return $this->fingerprints->parse($plain);
    }
}
