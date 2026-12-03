<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotWireAuthority;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Data\Ref;

final readonly class ControlPlaneSnapshotWireAuthority implements SnapshotWireAuthority
{
    public function __construct(private CentralDatabase $database, private SnapshotAuthorityGrants $grants) {}

    public function authorize(SnapshotWireRequestContext $request): AuthorityGrant
    {
        $db = $this->database->verified();
        $this->requireMembership($db, $request);

        return $this->grants->forAccount($db, $request->accountId, $request->operationId);
    }

    public function purchasedVersion(SnapshotWireRequestContext $request, string $slot): ?string
    {
        if ($request->operationName !== 'cp.entitlements.assign_vertical_slot' || $request->requestedSlot !== $slot) {
            throw new WireError('entitlement_unverifiable', 403, 'The slot does not match the admitted operation.');
        }
        $grant = $this->authorize($request);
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

    private function requireMembership(PostgresConnection $db, SnapshotWireRequestContext $request): void
    {
        $query = $db->table('identity.cp_identity_accounts as membership')->useWritePdo()
            ->join('identity.cp_identities as identity', 'identity.id', '=', 'membership.identity_id')
            ->where('membership.account_id', $request->accountId)->where('membership.identity_id', $request->actorId)
            ->where('membership.membership_status', 'active')->where('identity.status', 'active')->whereNull('identity.deleted_at');
        if ($request->mutation) {
            $hasManageCapability = $request->capabilities !== null
                ? ($request->hasCapability('entitlements.apps.manage') || $request->hasCapability('org.account.manage_ownership'))
                : ($request->activeRoleSlug !== null && $request->activeRoleSlug !== '');
            if ($request->issuerCell !== 'crm' || !$hasManageCapability) {
                throw new WireError('entitlement_unverifiable', 403, 'The active role cannot change account entitlements.');
            }
            $query->where('membership.is_owner', true);
        }
        if (!$query->exists()) {
            throw new WireError('entitlement_unverifiable', 403, 'The caller has no active account membership for this operation.');
        }
    }
}
