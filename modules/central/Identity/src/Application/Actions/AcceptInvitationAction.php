<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use DateTimeInterface;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityEventPublisher;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\InvitationRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Contracts\RequiresInvitationIssuerContext;
use FlexCrm\Modules\Identity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\Identity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\Identity\Domain\Identifier;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;

final readonly class AcceptInvitationAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private InvitationRepository $invitations,
        private IdentityEventPublisher $events,
        private SignedIdentityTokens $signer,
        private Clock $clock,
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
            throw IdentityProblems::forCode('invalid_invitation', 422);
        }
        $subjectKey = hash('sha256', $idempotencyKey);
        $invitation = $this->transactions->transaction(function () use ($identity, $claims, $id, $subjectKey, $tenant): object {
            $this->identities->lockActiveById($identity);
            $row = $this->invitations->lockById($id);
            if ($row === null || $row->account_id !== ($claims['aud'] ?? null) || $row->company_id !== ($claims['company_id'] ?? null)) {
                throw IdentityProblems::forCode('invalid_invitation', 422);
            }
            if ($row->accepting_identity !== null) {
                if ($row->accepting_identity !== $identity || $row->acceptance_key !== $subjectKey) {
                    throw IdentityProblems::forCode('invitation_already_accepted', 409);
                }

                // A previously claimed command must never re-enter CRM after a later account revocation.
                if ($row->accepted_at === null && (int) ($row->accepting_account_epoch ?? 1)
                    !== ($this->memberships->findAccountRevocationEpoch($identity, $row->account_id) ?? 1)) {
                    throw IdentityProblems::forCode('membership_revoked', 403);
                }

                return $row;
            }
            $nowTs = $this->clock->timestamp();
            if ($claims['exp'] <= $nowTs || strtotime((string) $row->expires_at) <= $nowTs) {
                throw IdentityProblems::forCode('invitation_expired', 410);
            }
            if ($tenant instanceof RequiresInvitationIssuerContext && !$tenant->hasIssuerContext($row)) {
                throw IdentityProblems::forCode('invitation_reissue_required', 409);
            }
            $epoch = $this->memberships->findAccountRevocationEpoch($identity, $row->account_id);
            $this->invitations->claimAcceptance($id, $identity, $subjectKey, $epoch);
            if ($tenant instanceof RequiresInvitationIssuerContext) {
                $tenant->pinAcceptanceProfile($row, $identity, $subjectKey);
            }

            return $row;
        });

        if ($invitation->accepted_at === null) {
            if ($tenant instanceof RequiresInvitationIssuerContext) {
                $tenant->accept(
                    $invitation->account_id, $invitation->company_id, $invitation->role_id,
                    $id, $identity, $subjectKey, $invitation->issuer_context ?? null,
                );
            } else {
                $tenant->accept($invitation->account_id, $invitation->company_id, $invitation->role_id, $id, $identity);
            }
            $this->transactions->transaction(function () use ($identity, $id, $invitation, $subjectKey, $tenant): void {
                $this->identities->lockActiveById($identity);
                $locked = $this->invitations->lockClaimedById($id, $identity);
                if ($locked === null || $locked->acceptance_key !== $subjectKey || $locked->account_id !== $invitation->account_id
                    || $locked->company_id !== $invitation->company_id || $locked->role_id !== $invitation->role_id
                    || $locked->invited_by !== $invitation->invited_by
                    || ($locked->issuer_context ?? null) !== ($invitation->issuer_context ?? null)) {
                    throw IdentityProblems::forCode('tenant_invitation_unavailable', 503);
                }
                if ($locked->accepted_at !== null) {
                    return;
                }
                $account = $invitation->account_id;
                $membership = $this->memberships->findMembership($identity, $account);
                if ($membership !== null && ($membership->membership_status === 'suspended'
                    || (int) $membership->account_revocation_epoch !== (int) ($locked->accepting_account_epoch ?? 1))) {
                    throw IdentityProblems::forCode('membership_revoked', 403);
                }
                $now = $this->clock->now();
                $this->invitations->markAccepted($id, $identity, $now);
                if ($tenant instanceof RequiresInvitationIssuerContext) {
                    $tenant->forgetAcceptanceProfile($locked);
                }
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
