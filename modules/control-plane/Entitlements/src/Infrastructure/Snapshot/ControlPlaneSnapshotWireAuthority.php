<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Presentation\Snapshot\SnapshotWireAuthority;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Data\Ref;

final readonly class ControlPlaneSnapshotWireAuthority implements SnapshotWireAuthority
{
    public function __construct(private CentralDatabase $database, private SnapshotAuthorityGrants $grants) {}

    public function authorize(WireCall $call): AuthorityGrant
    {
        $db = $this->database->verified();
        $this->requireMembership($db, $call);

        return $this->grants->forAccount($db, $call->context->accountId, $call->operationId);
    }

    public function purchasedVersion(WireCall $call, string $slot): ?string
    {
        if ($call->operation->name !== 'cp.entitlements.assign_vertical_slot' || $call->payload()->slot !== $slot) {
            throw new WireError('entitlement_unverifiable', 403, 'The slot does not match the admitted operation.');
        }
        $grant = $this->authorize($call);
        $db = $this->database->verified();
        $account = new Ref('flexcrm', 'account', $grant->accountId);

        // M1 purchases are the slots allocated by a completed provisioning saga.
        // Retain that evidence through local enable/disable commands.
        return $db->table('entitlements.trf_assignment_revisions as r')->useWritePdo()
            ->join('entitlements.trf_assignments as a', static function ($join): void {
                $join->on('a.space_id', '=', 'r.space_id')->on('a.id', '=', 'r.assignment_id');
            })
            ->join('entitlements.trf_plan_versions as v', static function ($join): void {
                $join->on('v.space_id', '=', 'r.space_id')->on('v.id', '=', 'r.plan_version_id');
            })
            ->join('provisioning.cp_provisioning_sagas as saga', static function ($join): void {
                $join->whereRaw("a.assignment_key = 'provision:' || saga.operation_id::text || ':' || r.slot");
            })
            ->where('saga.account_id', $grant->accountId)->where('saga.state', 'COMPLETED')
            ->where('r.space_id', $grant->spaceId)->where('r.slot', $slot)->whereNull('r.service_context')
            ->whereRaw('r.subject_key = (?::jsonb)::text', [$account->key()])
            ->where('r.revision', 1)->where('v.state', 'published')->orderByDesc('r.recorded_at')->value('v.id');
    }

    private function requireMembership(PostgresConnection $db, WireCall $call): void
    {
        $context = $call->context;
        $query = $db->table('identity.cp_identity_accounts as membership')->useWritePdo()
            ->join('identity.cp_identities as identity', 'identity.id', '=', 'membership.identity_id')
            ->where('membership.account_id', $context->accountId)->where('membership.identity_id', $context->actorId)
            ->where('membership.membership_status', 'active')->where('identity.status', 'active')->whereNull('identity.deleted_at');
        if ($call->operation->mutation) {
            if ($context->issuerCell !== 'crm-core' || $context->activeRoleSlug !== 'company_owner') {
                throw new WireError('entitlement_unverifiable', 403, 'The active role cannot change account entitlements.');
            }
            $query->where('membership.is_owner', true);
        }
        if (!$query->exists()) {
            throw new WireError('entitlement_unverifiable', 403, 'The caller has no active account membership for this operation.');
        }
    }
}
