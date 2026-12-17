<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Identity\Application\Ports\InvitationRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Contracts\RequiresInvitationIssuerContext;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\IdentityDatabase;
use FlexCrm\Modules\Identity\Infrastructure\IdentityService;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use JsonException;
use LogicException;
use RuntimeException;

final readonly class CrmTenantInvitationAcceptor implements RequiresInvitationIssuerContext
{
    private const array PROFILE_FIELDS = ['full_name', 'email', 'locale', 'timezone', 'profile_version'];

    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private InvitationRepository $invitations,
        private MembershipRepository $memberships,
        private WireProtocol $protocol,
        private WireClient $client,
    ) {}

    public function hasIssuerContext(object $invitation): bool
    {
        return $this->issuer($invitation) !== null;
    }

    private function issuer(object $row): ?WireContext
    {
        if (!is_string($row->issuer_context ?? null)) {
            return null;
        }
        try {
            $saved = json_decode($row->issuer_context, true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($saved) || count($saved) !== count(self::ISSUER_FIELDS) + 2
                || ($saved['issuer_cell'] ?? null) !== 'crm' || ($saved['audience_cell'] ?? null) !== 'central'
                || ($saved['invitation_id'] ?? null) !== $row->id || ($saved['target_role_id'] ?? null) !== $row->role_id
                || ($saved['actor_id'] ?? null) !== $row->invited_by || ($saved['account_id'] ?? null) !== $row->account_id
                || ($saved['company_id'] ?? null) !== $row->company_id) {
                return null;
            }
            $claims = array_intersect_key($saved, array_flip(self::ISSUER_FIELDS));
            // WireProtocol supplies a new timestamp and nonce when it signs each attempt.
            $context = WireContext::fromClaims(array_replace($claims, [
                'issuer_cell' => 'central', 'audience_cell' => 'crm',
                'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
            ]), $this->protocol->headers);

            return $context->scopeMode->isSystem() || $context->roleRevision < 1 || $context->accessEpoch < 1 ? null : $context;
        } catch (WireError|JsonException) {
            return null;
        }
    }

    private function claim(object $row, string $identity, string $key): Builder
    {
        $db = $this->database->connection();
        if ($db->transactionLevel() === 0) {
            throw IdentityProblems::proofUnavailable();
        }

        return $db->table('identity.cp_identities_invitations')->where([
            'id' => $row->id, 'account_id' => $row->account_id, 'company_id' => $row->company_id,
            'role_id' => $row->role_id, 'invited_by' => $row->invited_by,
            'accepting_identity' => $identity, 'acceptance_key' => $key,
        ]);
    }

    public function pinAcceptanceProfile(object $invitation, string $identity, string $acceptanceKey): void
    {
        $profile = array_intersect_key($this->identities->profile($identity), array_flip(self::PROFILE_FIELDS));
        $this->validateProfile($profile);
        $updated = $this->claim($invitation, $identity, $acceptanceKey)
            ->whereNull('accepted_at')->whereNull('acceptance_profile')
            ->update(['acceptance_profile' => json_encode($profile, JSON_THROW_ON_ERROR)]);
        if ($updated !== 1) {
            throw IdentityProblems::proofUnavailable();
        }
    }

    public function forgetAcceptanceProfile(object $invitation): void
    {
        $updated = $this->claim($invitation, $invitation->accepting_identity, $invitation->acceptance_key)
            ->whereNotNull('accepted_at')->whereNotNull('acceptance_profile')
            ->update(['acceptance_profile' => null]);
        if ($updated !== 1) {
            throw IdentityProblems::proofUnavailable();
        }
    }

    private function validateProfile(mixed $profile): void
    {
        if (!is_array($profile) || count($profile) !== count(self::PROFILE_FIELDS)
            || !is_int($profile['profile_version'] ?? null) || $profile['profile_version'] < 1) {
            throw IdentityProblems::forCode('tenant_invitation_unavailable', 503);
        }
        foreach (['full_name' => 200, 'email' => 254, 'locale' => 24, 'timezone' => 64] as $field => $limit) {
            if (!is_string($profile[$field] ?? null) || trim($profile[$field]) === ''
                || ($field === 'full_name' ? mb_strlen($profile[$field], 'UTF-8') : strlen($profile[$field])) > $limit) {
                throw IdentityProblems::forCode('tenant_invitation_unavailable', 503);
            }
        }
        if (!filter_var($profile['email'], FILTER_VALIDATE_EMAIL)) {
            throw IdentityProblems::forCode('tenant_invitation_unavailable', 503);
        }
    }

    public function accept(
        string $account,
        string $company,
        string $role,
        string $invitation,
        string $identity,
        ?string $acceptanceKey = null,
        ?string $issuerContext = null,
    ): void {
        $this->database->refuseInsideTransaction('tenant_invitation_unavailable');
        $budget = WireDeadlineBudget::start(2000);
        $dispatch = $this->database->transaction(function (Connection $db) use (
            $account, $company, $role, $invitation, $identity, $acceptanceKey, $issuerContext,
        ): ?array {
            $db->unprepared("SET LOCAL lock_timeout = '100ms'; SET LOCAL statement_timeout = '500ms'");
            $this->identities->lock($db, $identity);
            $row = $this->invitations->lockById($invitation);
            if ($row === null || $row->id !== $invitation || $row->account_id !== $account
                || $row->company_id !== $company || $row->role_id !== $role || $row->accepting_identity !== $identity
                || $acceptanceKey === null || !hash_equals($acceptanceKey, (string) $row->acceptance_key)
                || $issuerContext === null || $issuerContext !== $row->issuer_context || ($issuer = $this->issuer($row)) === null) {
                // A claimed invitation may have committed remotely. Never clear or replace its claim.
                throw IdentityProblems::forCode('tenant_invitation_unavailable', 503);
            }
            if ($row->accepted_at !== null) {
                return null;
            }
            $membership = $this->memberships->requireActiveAccount($issuer->actorId, $account);
            if ($membership->incarnation !== $issuer->incarnation || (int) $membership->policy_epoch !== $issuer->policyEpoch) {
                throw IdentityProblems::forCode('invitation_authorization_changed', 409);
            }
            // CRM includes the profile in its custody digest. Never rebuild a missing snapshot on retry.
            $profile = json_decode((string) $row->acceptance_profile, true, 3);
            $this->validateProfile($profile);

            return [$issuer, $profile];
        });
        if ($dispatch === null) {
            return;
        }
        [$issuer, $profile] = $dispatch;
        $key = hash('sha256', "crm.org.accept_invitation:v1\0".$invitation."\0".$identity."\0".$acceptanceKey);
        try {
            $result = $this->client->call(
                new WireOperation('crm.org.accept_invitation', 'POST', '/internal/v1/org/accept-invitation', true),
                $issuer,
                $invitation,
                $key,
                json_encode(['invitation_id' => $invitation, 'identity_id' => $identity, 'target_role_id' => $role,
                    'profile' => $profile], JSON_THROW_ON_ERROR),
                budget: $budget,
            )->result;
        } catch (RuntimeException|LogicException|JsonException) {
            throw IdentityProblems::forCode('tenant_invitation_unavailable', 503);
        }
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || $result->data === null
            || count(get_object_vars($result->data)) !== 3 || ($result->data->account_id ?? null) !== $account
            || ($result->data->company_id ?? null) !== $company || ($result->data->org_user_id ?? null) !== $identity) {
            throw IdentityProblems::forCode('tenant_invitation_unavailable', 503);
        }
    }
}
