<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use DateTimeInterface;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityEventPublisherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\InvitationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\GlobalIdentity\Domain\Identifier;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;

final readonly class AcceptInvitationAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private MembershipRepositoryPort $memberships,
        private InvitationRepositoryPort $invitations,
        private IdentityEventPublisherPort $events,
        private SignedIdentityTokens $signer,
        private ClockPort $clock,
    ) {}

    /** @return array{account_id: string, company_id: string, org_user_id: string} */
    public function execute(
        string $identity,
        string $token,
        TenantInvitationAcceptor $tenant,
        string $idempotencyKey,
    ): array {
        $this->transactions->refuseInsideTransaction('tenant_invitation_unavailable');
        $claims = $this->signer->open($token, 'identity-invitation+jwt');
        $id = $claims['jti'] ?? null;
        if (!Identifier::valid($id) || !is_int($claims['exp'] ?? null)) {
            throw new IdentityProblem('invalid_invitation', 422);
        }
        $subjectKey = hash('sha256', $idempotencyKey);
        $invitation = $this->transactions->transaction(function () use ($identity, $claims, $id, $subjectKey): object {
            $this->identities->lockActiveById($identity);
            $row = $this->invitations->lockById($id);
            if ($row === null || $row->account_id !== ($claims['aud'] ?? null) || $row->company_id !== ($claims['company_id'] ?? null)) {
                throw new IdentityProblem('invalid_invitation', 422);
            }
            if ($row->accepting_identity !== null) {
                if ($row->accepting_identity !== $identity || $row->acceptance_key !== $subjectKey) {
                    throw new IdentityProblem('invitation_already_accepted', 409);
                }

                return $row;
            }
            $nowTs = $this->clock->timestamp();
            if ($claims['exp'] <= $nowTs || strtotime((string) $row->expires_at) <= $nowTs) {
                throw new IdentityProblem('invitation_expired', 410);
            }
            $epoch = $this->memberships->findAccountRevocationEpoch($identity, $row->account_id);
            $this->invitations->claimAcceptance($id, $identity, $subjectKey, $epoch);

            return $row;
        });

        if ($invitation->accepted_at === null) {
            $tenant->accept($invitation->account_id, $invitation->company_id, $invitation->role_id, $id, $identity);
            $this->transactions->transaction(function () use ($identity, $id, $invitation): void {
                $this->identities->lockActiveById($identity);
                $locked = $this->invitations->lockClaimedById($id, $identity);
                if ($locked === null || $locked->accepted_at !== null) {
                    return;
                }
                $account = $invitation->account_id;
                $membership = $this->memberships->findMembership($identity, $account);
                if ($membership !== null && ($membership->membership_status === 'suspended'
                    || (int) $membership->account_revocation_epoch !== (int) ($locked->accepting_account_epoch ?? 1))) {
                    throw new IdentityProblem('membership_revoked', 403);
                }
                $now = $this->clock->now();
                $this->invitations->markAccepted($id, $identity, $now);
                $this->memberships->activateMembership($identity, $account, $invitation->company_id, $now);
                $this->events->append('identity.membership.granted', $identity, [
                    'identity_id' => $identity,
                    'account_id' => $account,
                    'granted_at' => $now->format(DateTimeInterface::ATOM),
                ], $account);
            });
        }

        return [
            'account_id' => $invitation->account_id,
            'company_id' => $invitation->company_id,
            'org_user_id' => $identity,
        ];
    }
}
