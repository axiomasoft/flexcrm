<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use DateTimeImmutable;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Application\Quotas\ThreePhaseSeatCustodyService;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use Illuminate\Database\QueryException;

final readonly class InvitationService
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private PgConnectionResolver $connections,
        private ControlPlaneIdentityWireClient $wire,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private ThreePhaseSeatCustodyService $custody,
    ) {}

    public function issue(array $claims, string $operation, array $input): array
    {
        return $this->wire->issueInvitation($claims, $operation, [
            'company_id' => $claims['company_id'], 'delivery_email' => $input['delivery_email'],
            'target_role_id' => $input['target_role_id'], 'invited_by_identity_id' => $claims['actor_id'],
            'expires_in_seconds' => $input['expires_in_seconds'],
        ]);
    }

    public function store(array $claims, array $input, array $receipt): array
    {
        $id = $receipt['invitation_id'] ?? null;
        $expiresAt = $receipt['expires_at'] ?? null;
        $hash = $receipt['token_hash'] ?? null;
        if (is_string($receipt['invitation_token'] ?? null)) {
            $hash = self::tokenHash($receipt['invitation_token']);
        }
        if (!is_string($id) || preg_match(WireContext::UUID_V7, $id) !== 1 || !is_string($expiresAt)
            || strtotime($expiresAt) === false || !is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
            throw new WireError('invitation_receipt_incomplete', 503, 'Control Plane did not supply the invitation token digest.', true);
        }
        $db = $this->connections->connection();
        $db->insert(
            "INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash, intended_role_id,
                department_id, invited_by_user_id, expires_at)
                VALUES (?, ?, ?, pg_catalog.decode(?, 'hex'), ?, ?, ?, ?)",
            [$id, $claims['company_id'], $input['delivery_email'], $hash, $input['target_role_id'],
                $input['department_id'] ?? null, $claims['actor_id'], $expiresAt],
        );

        return ['id' => $id, 'company_id' => $claims['company_id'], 'status' => 'pending', 'expires_at' => $expiresAt];
    }

    /** The Control Plane verifies the token and the current interactive identity before calling this port. */
    public function accept(array $claims, array $acceptance, ?WireDeadlineBudget $deadline = null): array
    {
        $this->wire->refuseInsideTransaction();
        $id = $acceptance['invitation_id'];
        $identity = $acceptance['identity_id'];
        $account = $claims['account_id'];
        $company = $claims['company_id'];
        $result = ['account_id' => $account, 'company_id' => $company, 'org_user_id' => $identity];
        $done = $this->transactions->run(function () use ($claims, $acceptance, $identity): bool {
            if ($this->lockInvitation($claims, $acceptance)) {
                return true;
            }
            $allocation = $this->connections->connection()->table('org.org_users')->useWritePdo()
                ->where('id', $identity)->where('status', 'active')->where('seat_state', 'active')
                ->whereNull('deleted_at')->value('seat_allocation_ref');
            if ($allocation === null) {
                return false;
            }
            $this->persistAcceptance($claims, $acceptance, $allocation);

            return true;
        });
        if ($done) {
            return $result;
        }

        $digest = JcsDigest::ofCanonical((new JcsCanonicalizer())->canonicalize(
            json_encode($acceptance, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true,
        ));
        try {
            $this->custody->acquire($claims, $id, 'org.seats.max', $identity, $digest,
                function () use ($claims, $acceptance): void {
                    $this->lockInvitation($claims, $acceptance);
                },
                function (string $operation, string $allocation) use ($claims, $acceptance): void {
                    if (!$this->lockInvitation($claims, $acceptance)) {
                        $this->persistAcceptance($claims, $acceptance, $allocation);
                    }
                },
                $deadline,
            );
        } catch (WireError $error) {
            throw $error->errorCode === 'idempotency_payload_mismatch' ? self::alreadyAccepted() : $error;
        }

        return $result;
    }

    private function persistAcceptance(array $claims, array $acceptance, string $allocation): void
    {
        $db = $this->connections->connection();
        $company = $claims['company_id'];
        $identity = $acceptance['identity_id'];
        $profile = $acceptance['profile'];
        try {
            $created = $db->scalar(
                'SELECT org.finalize_invitation_seat_v1(?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::bigint)',
                [$acceptance['invitation_id'], $identity, $allocation, $profile['full_name'],
                    $profile['email'], $profile['locale'], $profile['timezone'], $profile['profile_version']],
                useReadPdo: false,
            );
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === 'P0001') {
                $message = $error->errorInfo[2] ?? '';
                if (str_contains($message, 'membership_revoked')) {
                    throw new WireError('membership_revoked', 403, 'The identity is inactive in the tenant.');
                }
                if (str_contains($message, 'seat_already_allocated')) {
                    throw new WireError('seat_already_allocated', 409, 'The identity already holds a different seat.');
                }
            }
            if (($error->errorInfo[0] ?? null) === '55P03') {
                throw new WireError('command_in_progress', 409, 'The membership is being updated.', true, 1);
            }
            throw $error;
        }
        $db->table('org.org_company_members')->upsert(['company_id' => $company, 'user_id' => $identity, 'deleted_at' => null],
            ['company_id', 'user_id'], ['deleted_at']);
        $db->table('org.org_invitations')->where('company_id', $company)->where('id', $acceptance['invitation_id'])
            ->update(['status' => 'accepted', 'accepted_by_identity_id' => $identity, 'accepted_at' => $db->raw('pg_catalog.clock_timestamp()')]);
        if ($created === true) {
            $actor = new OrgActorContext($claims['account_id'], $company, $claims['company_mode'], $identity, actorType: 'system');
            $this->outbox->publish($actor, new OrgDomainEvent($this->uuids->nextUuidV7(), 'org.user.activated',
                new DateTimeImmutable(), 'org:user:'.$identity,
                ['user_id' => $identity, 'company_id' => $company, 'status' => 'active']), 1, 1, $company);
        }
    }

    private function lockInvitation(array $claims, array $acceptance): bool
    {
        $db = $this->connections->connection();
        $scope = $this->transactions->scope();
        if ($scope->accountId !== $claims['account_id'] || $scope->scopeId !== $claims['company_id']) {
            throw new WireError('tenant_scope_mismatch', 403, 'Invitation company does not match the verified scope.');
        }
        if (!$this->transactions->acquireAdvisoryXactLock('org:invitation:'.$acceptance['invitation_id'])) {
            throw new WireError('command_in_progress', 409, 'Invitation acceptance is in progress.', true);
        }
        $row = $db->table('org.org_invitations')->where(['id' => $acceptance['invitation_id'], 'company_id' => $scope->scopeId,
            'intended_role_id' => $acceptance['target_role_id']])->lockForUpdate()->first();
        if ($row === null) {
            throw new WireError('invalid_invitation', 404, 'The invitation is unavailable.');
        }
        if ($row->status === 'accepted') {
            if ($row->accepted_by_identity_id === $acceptance['identity_id']) {
                return true;
            }
            throw self::alreadyAccepted();
        }
        if ($row->status !== 'pending' || new DateTimeImmutable($row->expires_at) <= new DateTimeImmutable()) {
            throw new WireError('invitation_expired', 410, 'The invitation is expired or revoked.');
        }

        return false;
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function alreadyAccepted(): WireError
    {
        return new WireError('invitation_already_accepted', 409, 'This invitation is already bound to an authenticated identity.');
    }
}
