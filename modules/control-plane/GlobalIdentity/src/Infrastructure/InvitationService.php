<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\GlobalIdentity\Domain\Identifier;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Database\Connection;

final readonly class InvitationService
{
    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private IdentityEvents $events,
        private SignedIdentityTokens $signer,
    ) {}

    public function issue(string $account, string $company, string $role, string $inviter, string $email, int $ttl, array $key): array
    {
        return $this->database->transaction(function (Connection $db) use ($account, $company, $role, $inviter, $email, $ttl, $key): array {
            $this->identities->lock($db, $inviter);
            $id = UuidV7::generate();
            $expires = now()->addSeconds($ttl);
            $db->table('identity.cp_identities_invitations')->insert([
                'id' => $id, 'account_id' => $account, 'company_id' => $company, 'role_id' => $role,
                'invited_by' => $inviter, 'delivery_email' => $email, 'expires_at' => $expires,
            ]);

            return [
                'invitation_id' => $id, 'expires_at' => $expires->toIso8601String(),
                'invitation_token' => $this->signer->seal($key, 'identity-invitation+jwt', [
                    'jti' => $id, 'aud' => $account, 'company_id' => $company, 'exp' => $expires->timestamp,
                ]),
            ];
        });
    }

    public function accept(string $identity, string $token, TenantInvitationAcceptor $tenant, string $idempotencyKey): array
    {
        $this->database->refuseInsideTransaction('tenant_invitation_unavailable');
        $claims = $this->signer->open($token, 'identity-invitation+jwt');
        $id = $claims['jti'] ?? null;
        if (!Identifier::valid($id) || !is_int($claims['exp'] ?? null)) {
            throw new IdentityProblem('invalid_invitation', 422);
        }
        $subjectKey = hash('sha256', $idempotencyKey);
        $invitation = $this->database->transaction(function (Connection $db) use ($identity, $claims, $id, $subjectKey): object {
            $this->identities->lock($db, $identity);
            $rows = $db->table('identity.cp_identities_invitations')->where('id', $id);
            $row = $rows->lockForUpdate()->first();
            if ($row === null || $row->account_id !== ($claims['aud'] ?? null) || $row->company_id !== ($claims['company_id'] ?? null)) {
                throw new IdentityProblem('invalid_invitation', 422);
            }
            if ($row->accepting_identity !== null) {
                if ($row->accepting_identity !== $identity || $row->acceptance_key !== $subjectKey) {
                    throw new IdentityProblem('invitation_already_accepted', 409);
                }

                return $row;
            }
            if ($claims['exp'] <= now()->timestamp || strtotime($row->expires_at) <= now()->timestamp) {
                throw new IdentityProblem('invitation_expired', 410);
            }
            $epoch = $db->table('identity.cp_identity_accounts')->where('identity_id', $identity)
                ->where('account_id', $row->account_id)->value('account_revocation_epoch');
            $rows->update(['accepting_identity' => $identity, 'acceptance_key' => $subjectKey, 'accepting_account_epoch' => $epoch]);

            return $row;
        });

        if ($invitation->accepted_at === null) {
            $tenant->accept($invitation->account_id, $invitation->company_id, $invitation->role_id, $id, $identity);
            $this->database->transaction(function (Connection $db) use ($identity, $id, $invitation): void {
                $this->identities->lock($db, $identity);
                $invites = $db->table('identity.cp_identities_invitations')->where('id', $id)->where('accepting_identity', $identity);
                $locked = $invites->lockForUpdate()->first();
                if ($locked->accepted_at !== null) {
                    return;
                }
                $account = $invitation->account_id;
                $key = ['identity_id' => $identity, 'account_id' => $account];
                $memberships = $db->table('identity.cp_identity_accounts');
                $membership = (clone $memberships)->where($key)->first();
                if ($membership !== null && ($membership->membership_status === 'suspended'
                    || (int) $membership->account_revocation_epoch !== (int) ($locked->accepting_account_epoch ?? 1))) {
                    throw new IdentityProblem('membership_revoked', 403);
                }
                $invites->update(['accepted_at' => now(), 'delivery_email' => '']);
                $memberships->insertOrIgnore($key + ['last_company_id' => $invitation->company_id]);
                $db->table('identity.cp_identity_accounts')->where($key)->where('membership_status', 'removed')->update([
                    'membership_status' => 'active', 'removed_at' => null, 'joined_at' => now(),
                    'last_company_id' => $invitation->company_id,
                ]);
                $this->events->append($db, 'identity.membership.granted', $identity, $key + ['granted_at' => now()->toIso8601String()], $account);
            });
        }

        return ['account_id' => $invitation->account_id, 'company_id' => $invitation->company_id, 'org_user_id' => $identity];
    }
}
