<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGateway;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\OrgMutationPolicy;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use PDOException;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;

final readonly class AcceptInvitationAction
{
    public function __construct(
        private OrgTransaction $transactions,
        private MemberAuthority $authority,
        private OrgInvitationRepository $invitations,
        private OrgDirectoryRepository $directory,
        private OrgMutationPolicy $policy,
        private IdentityWireGateway $gateway,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
        private CustodyEffectStore $effects,
        private AcquireQuotaCustodyAction $custody,
    ) {}

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $acceptance
     * @return array{account_id: string, company_id: string, org_user_id: string}
     */
    public function execute(array $claims, array $acceptance, ?Closure $remainingMs = null): array
    {
        $this->gateway->refuseInsideTransaction();
        $id = (string) $acceptance['invitation_id'];
        $identity = (string) $acceptance['identity_id'];
        $account = (string) $claims['account_id'];
        $company = (string) $claims['company_id'];
        $result = ['account_id' => $account, 'company_id' => $company, 'org_user_id' => $identity];

        $done = $this->transactions->run(function () use ($claims, $acceptance, $identity): bool {
            if ($this->lockInvitation($claims, $acceptance)) {
                return true;
            }
            $allocation = $this->invitations->findActiveSeatAllocation($identity);
            if ($allocation === null) {
                return false;
            }
            $this->persistAcceptance($claims, $acceptance, $allocation);

            return true;
        });
        if ($done) {
            return $result;
        }

        $digest = $this->effects->canonicalDigest($acceptance);
        try {
            $finalized = $this->custody->execute(
                $claims,
                $id,
                'org.seats.max',
                $identity,
                $digest,
                function () use ($claims, $acceptance): void {
                    $this->lockInvitation($claims, $acceptance);
                },
                function (string $operation, string $allocation) use ($claims, $acceptance): void {
                    if (!$this->lockInvitation($claims, $acceptance)) {
                        $this->persistAcceptance($claims, $acceptance, $allocation);
                    }
                },
                $remainingMs,
            );
            if (!$finalized && !$this->transactions->run(fn (): bool => $this->lockInvitation($claims, $acceptance))) {
                throw OrganizationProblems::fromCode('custody_failed', 409);
            }
        } catch (DomainProblem $error) {
            if (($error->legacyV1Code() ?? $error->errorCode) === 'idempotency_payload_mismatch') {
                throw OrganizationProblems::fromCode('invitation_already_accepted', 409);
            }
            throw $error;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $acceptance
     */
    private function persistAcceptance(array $claims, array $acceptance, string $allocation): void
    {
        $company = (string) $claims['company_id'];
        $identity = (string) $acceptance['identity_id'];
        $epoch = $this->invitations->finalizeAcceptance(
            $company, (string) $acceptance['invitation_id'], $identity, $allocation, $acceptance['profile'],
        );
        if ($epoch !== null) {
            $actor = new OrgActorContext(
                (string) $claims['account_id'], $company, (string) $claims['company_mode'], $identity, actorType: 'system',
            );
            $this->outbox->publish(
                $actor,
                new OrgDomainEvent(
                    $this->uuids->nextUuidV7(), 'org.user.activated', new DateTimeImmutable(), 'org:user:'.$identity,
                    ['user_id' => $identity, 'company_id' => $company, 'status' => 'active'],
                ),
                $epoch,
                $epoch,
                $company,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $acceptance
     */
    private function lockInvitation(array $claims, array $acceptance): bool
    {
        try {
            $scope = $this->transactions->scope();
            if ($scope->accountId !== $claims['account_id'] || $scope->scopeId !== $claims['company_id']) {
                throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
            }
            if (!$this->transactions->acquireAdvisoryXactLock('org:member-removal:'.$scope->accountId)
                || !$this->transactions->acquireAdvisoryXactLock('org:invitation:'.$acceptance['invitation_id'])) {
                throw OrganizationProblems::fromCode('command_in_progress', 409, true);
            }
            $row = $this->invitations->findAndLockInvitation(
                (string) $scope->scopeId, (string) $acceptance['invitation_id'], (string) $acceptance['target_role_id'],
            );
            if ($row === null || $row['invited_by_user_id'] !== $scope->actorId || $scope->actorId !== $claims['actor_id']) {
                throw OrganizationProblems::fromCode('invalid_invitation', 404);
            }
            $live = $this->directory->wireAuthority($scope->accountId, $scope->actorId, 100);
            if ($row['issuer_active'] === null || $live['policy_epoch'] < 1 || $live['org_epoch'] < 1
                || $live['policy_epoch'] < $claims['policy_epoch'] || $live['org_epoch'] < $claims['org_epoch']) {
                throw OrganizationProblems::fromCode('authorization_changed', 409, true);
            }
            if (!$row['issuer_active'] || $live['policy_epoch'] > $claims['policy_epoch'] || $live['org_epoch'] > $claims['org_epoch']
                || $scope->activeRoleId !== $claims['active_role_id'] || $scope->activeRoleSlug !== $claims['active_role_slug']
                || $claims['role_revision'] < 1) {
                throw OrganizationProblems::fromCode('authorization_changed', 409);
            }
            if (!$live['active']) {
                throw OrganizationProblems::fromCode('authorization_changed', 409, true);
            }
            // The signed invitation has no browser session. Fence the original role and access epoch.
            $this->policy->assertMutationAllowed(
                $scope->accountId, $scope->scopeId, $scope->actorId, $scope->activeRoleId,
                $claims['access_epoch'], $claims['role_revision'], sessionEpoch: 0,
            );
        } catch (PDOException $error) {
            // A failed authority read cannot prove revocation or justify releasing an acquired seat.
            if (in_array($error->errorInfo[0] ?? $error->getCode(), ['55P03', '57014'], true)) {
                throw $error;
            }
            throw OrganizationProblems::fromCode('authority_unavailable', 503, true);
        }
        if ($row['status'] === 'accepted') {
            if ($row['accepted_by_identity_id'] === $acceptance['identity_id']) {
                return true;
            }
            throw OrganizationProblems::fromCode('invitation_already_accepted', 409);
        }
        if ($row['status'] !== 'pending' || new DateTimeImmutable($row['expires_at']) <= new DateTimeImmutable()) {
            throw OrganizationProblems::fromCode('invitation_expired', 410);
        }

        $this->authority->assertAssignable($scope->scopeId, $acceptance['target_role_id']);
        $this->invitations->checkResume($acceptance['invitation_id'], $acceptance['identity_id']);

        return false;
    }
}
