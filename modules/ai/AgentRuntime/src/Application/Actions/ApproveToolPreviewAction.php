<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Actions;

use FlexCrm\Modules\AgentRuntime\Application\Ports\{ConfirmationStore, RunStateStore, ToolExecutor};
use FlexCrm\Modules\AgentRuntime\Application\Services\{ArgumentsFingerprint, BoundaryGuard, CanonicalToolRegistry, ConfirmationGate, DualNarrowingAuthorizer, PiiMaskingGateway};
use FlexCrm\Modules\AgentRuntime\Contracts\{RuntimeFailure, ToolCommand};
use FlexCrm\Modules\AgentRuntime\Domain\{ApprovalProof, RunState};
use FlexCrm\Modules\AgentRuntime\Application\Ports\DisclosureSanitizer;
use stdClass;

final readonly class ApproveToolPreviewAction
{
    public function __construct(
        private ConfirmationStore $store,
        private ConfirmationGate $gate,
        private CanonicalToolRegistry $registry,
        private DualNarrowingAuthorizer $authorizer,
        private RunStateStore $runs,
        private BoundaryGuard $boundary,
        private ArgumentsFingerprint $fingerprints,
        private ToolExecutor $tools,
        private PiiMaskingGateway $pii,
        private DisclosureSanitizer $sanitizer,
    ) {}

    /** @return array{status: int, body: array<string, mixed>} */
    public function execute(string $previewId, ApprovalProof $proof): array
    {
        $this->fingerprints->assertKey($proof->key);
        $preview = $this->store->find($proof->approver, $previewId);
        if ($preview->status === 'invalidated_policy_drift' || ($preview->status === 'prepared_awaiting_hitl' && $preview->expired)) {
            throw new RuntimeFailure(403, 'invalidated_policy_drift');
        }
        if ($preview->key !== $proof->key || !hash_equals($preview->fingerprint, $proof->fingerprint)) {
            throw new RuntimeFailure(403, 'confirmation_args_mismatch');
        }
        $state = $this->loadRun($proof, $preview->runId);
        $run = $state->context;
        $initiator = $run->initiator;
        if ($run->sessionId !== $preview->sessionId || $initiator->actor() !== $preview->actor
            || $initiator->role() !== $preview->role || $initiator->policyEpoch !== $preview->policyEpoch
            || $initiator->tariffEpoch !== $preview->tariffEpoch) {
            throw new RuntimeFailure(403, 'invalidated_policy_drift');
        }
        $handler = $this->registry->resolve($preview->tool);
        $tool = $handler->definition();
        if ($tool->contractHash !== $preview->contractHash || $tool->capability !== $preview->capability) {
            throw new RuntimeFailure(403, 'invalidated_policy_drift');
        }
        $this->authorizer->authorize($run, $tool, approver: $proof->approver);
        $arguments = $this->gate->arguments($preview, new ToolCommand($run, $tool, $preview->target, new stdClass(),
            $preview->id, $preview->expectedVersion, [], $proof->approver));
        $target = $handler->target($arguments);
        if ($target->type !== $preview->target->type || $target->id !== $preview->target->id
            || !hash_equals($preview->fingerprint, $this->fingerprints->of($run, $tool, $arguments))) {
            throw new RuntimeFailure(403, 'confirmation_args_mismatch');
        }
        $grants = $this->authorizer->authorize($run, $tool, $target, $proof->approver);
        $this->boundary->assertAllowed($state, $tool, $grants);
        $dispatch = $this->store->claim($preview, $proof, $state->integrity);
        if ($dispatch->response !== null) {
            return ['status' => $dispatch->status, 'body' => [...$dispatch->response, 'replayed' => true]];
        }

        $command = new ToolCommand($run, $tool, $target, $arguments, $preview->id, $preview->expectedVersion,
            [$tool->capability], $proof->approver);
        $status = 200;
        try {
            $result = $dispatch->resume ? $this->tools->reconcile($command) : $this->tools->call($command);
        } catch (RuntimeFailure $error) {
            if ($error->reason !== 'occ_version_drift') {
                throw $error;
            }
            $result = ['code' => 'occ_version_drift'];
            $status = 409;
        }
        if ($result === null) {
            throw new RuntimeFailure(409, 'command_in_progress');
        }
        $body = $this->pii->maskStructured($run, $this->sanitizer->structured($result));
        $this->store->finish($preview, $proof, $status, $body);

        return ['status' => $status, 'body' => [...$body, 'replayed' => $dispatch->resume]];
    }

    private function loadRun(ApprovalProof $proof, string $id): RunState
    {
        try {
            return $this->runs->load($proof->approver, $id);
        } catch (RuntimeFailure $error) {
            if ($error->reason === 'context_role_switched') {
                throw new RuntimeFailure(403, 'invalidated_policy_drift');
            }
            throw $error;
        }
    }
}
