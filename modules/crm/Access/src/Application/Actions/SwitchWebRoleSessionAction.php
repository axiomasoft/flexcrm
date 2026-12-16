<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\Access\Application\Ports\AccessOutbox;
use FlexCrm\Modules\Access\Application\Ports\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Application\Services\ActiveRoleSelectionPolicy;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifier;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;

final readonly class SwitchWebRoleSessionAction
{
    public function __construct(
        private ScopedDatabasePort $database,
        private ActiveRoleSessionRepository $sessions,
        private UuidGenerator $ids,
        private SignedSnapshotVerifier $verifier,
        private AccessOutbox $outbox,
    ) {}

    public function execute(
        string $accountId,
        string $companyId,
        string $actorId,
        string $sessionKey,
        string $roleId,
        string $idempotencyKey,
        ?string $traceparent,
        bool $initial = false,
        ?string $expectedRole = null,
    ): array {
        if ($this->database->isActive()) {
            throw AccessControlProblems::fromCode('transaction_scope_violation', 503);
        }
        $digest = $this->sessions->canonicalSwitchDigest($companyId, $roleId);
        $receiptKey = hash('sha256', $sessionKey.':'.$idempotencyKey);
        [$snapshot, $isRoot] = $this->database->run(function () use ($accountId, $companyId, $actorId, $roleId): array {
            $db = $this->sessions->assertBoundConnection($accountId, $companyId, $actorId);
            $isRoot = $this->sessions->assertActiveMember($db, $companyId, $actorId, true, false);
            ActiveRoleSelectionPolicy::targetRole($this->sessions->listAssignableRoles($db, $companyId, $actorId, false), $roleId);

            return [$this->sessions->fetchPolicyRow($db, $accountId, false), $isRoot];
        });

        // Key material is read before the write transaction opens.
        $policy = $this->verifier->verify($accountId, $snapshot->payload_jcs, $snapshot->ed25519_sig, $snapshot->key_id);
        ActiveRoleSelectionPolicy::assertFreshSnapshot($policy);
        ActiveRoleSelectionPolicy::assertHoldingAllowed($isRoot, $policy);

        return $this->database->run(function () use (
            $accountId, $companyId, $actorId, $sessionKey, $roleId, $receiptKey, $digest, $snapshot, $policy, $traceparent, $initial, $expectedRole,
        ): array {
            $db = $this->sessions->assertBoundConnection($accountId, $companyId, $actorId);
            if (!$this->sessions->acquireUserAccessLock($db, $actorId)) {
                throw AccessControlProblems::fromCode('command_in_progress', 409, true);
            }
            $isRoot = $this->sessions->assertActiveMember($db, $companyId, $actorId, true);
            if (get_object_vars($this->sessions->fetchPolicyRow($db, $accountId, true)) !== get_object_vars($snapshot)) {
                throw AccessControlProblems::fromCode('authorization_changed', 409, true);
            }
            ActiveRoleSelectionPolicy::assertFreshSnapshot($policy);
            ActiveRoleSelectionPolicy::assertHoldingAllowed($isRoot, $policy);
            $old = $this->sessions->findWebSession($db, $sessionKey, $actorId, $companyId, true);
            $roles = $this->sessions->listAssignableRoles($db, $companyId, $actorId, true);
            $role = ActiveRoleSelectionPolicy::targetRole($roles, $roleId);
            if ($role->company_id !== null && !$this->sessions->lockCompanyRoleRevision($db, $roleId, $companyId, (int) $role->role_revision)) {
                throw AccessControlProblems::fromCode('role_inactive', 403);
            }
            if ($old !== null && !$old->unexpired) {
                throw AccessControlProblems::fromCode('role_inactive', 403);
            }
            $receipt = $this->sessions->findSwitchReceipt($db, $companyId, $accountId, $actorId, $receiptKey, $digest);
            if ($receipt !== null) {
                return $receipt;
            }
            if (($expectedRole !== null && $expectedRole !== $old?->active_role_id)
                || ($initial && ActiveRoleSelectionPolicy::selection($old, $roles)['initial_role'] !== $roleId)) {
                throw AccessControlProblems::fromCode('active_role_mismatch', 409);
            }
            $capabilitiesHash = ActiveRoleSelectionPolicy::capabilitiesHash($companyId, $role->id, (int) $role->role_revision, $policy->policy_epoch);
            $saved = $this->sessions->persistRoleSwitch(
                $db, $accountId, $companyId, $actorId, $sessionKey, $role, $old, $receiptKey, $digest, $policy->policy_epoch, $capabilitiesHash,
            );
            $this->outbox->publishRoleSwitch(
                $db,
                $this->ids->nextUuidV7(),
                $accountId,
                $companyId,
                $actorId,
                $role->id,
                $saved['sequence'],
                $saved['session_epoch'],
                $traceparent ?? ActiveRoleSelectionPolicy::newTraceparent(),
                $saved['payload'],
                ActiveRoleSwitchService::CONSUMERS,
            );

            return $saved['response'];
        });
    }
}
