<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotPolicy as SnapshotPolicyApi;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerEntitlementReader;
use Illuminate\Database\PostgresConnection;
use LogicException;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;

final readonly class TarifflerSnapshotPolicy implements SnapshotPolicyApi
{
    public function __construct(private TarifflerEntitlementReader $reader, private CatalogStore $catalog) {}

    /** @return array{array<string, bool>, array<string, string|null>, list<string>} */
    public function decisions(
        object $tx,
        AuthorityGrant $grant,
        DateTimeImmutable $effectiveAt,
        ?int $mutationEpoch = null,
    ): array {
        $db = $this->connection($tx);
        if ($this->catalog->connection() !== $db || ($mutationEpoch === null) !== ($db->transactionLevel() === 0)) {
            throw new LogicException('Tariffler snapshots require the verified central connection and matching transaction boundary.');
        }
        $definitions = $db->table('entitlements.trf_features')->useWritePdo()->where('space_id', $grant->spaceId)
            ->orderByDesc('definition_version')->get(['feature_key', 'kind'])->unique('feature_key');
        $keys = $definitions->pluck('feature_key')->all();
        $decisions = $mutationEpoch === null
            ? $this->reader->decideMany($grant, $keys, $effectiveAt)
            : $this->reader->decideWithinPolicyMutation($grant, $keys, $effectiveAt, $mutationEpoch);
        $features = $limits = $blocked = [];
        foreach ($definitions as $definition) {
            $name = $definition->feature_key;
            $decision = $decisions[$name];
            if (!$decision->allowed && !in_array($decision->reason, ['no_rule', 'rule_denied', 'local_block'], true)) {
                throw new WireError('entitlement_snapshot_stale', 503, 'Tariff policy could not be evaluated.', true);
            }
            if ($definition->kind === 'boolean') {
                $features[$name] = $decision->allowed;
            } else {
                $limits[$name] = $decision->allowed ? $decision->limit : '0';
            }
            if ($decision->reason === 'local_block') {
                $blocked[] = $name;
            }
        }
        sort($blocked, SORT_STRING);

        return [$features, $limits, $blocked];
    }

    public function policy(
        object $tx,
        AuthorityGrant $grant,
        int $epoch,
        DateTimeImmutable $time,
        array $features,
        array $limits,
    ): SnapshotPolicy {
        $db = $this->connection($tx);
        $account = $db->table('provisioning.cp_accounts')->useWritePdo()->where('id', $grant->accountId)
            ->whereNull('deleted_at')->whereIn('status', ['active', 'provisioning', 'suspended', 'archiving'])
            ->lock('for no key update nowait')->first(['org_mode', 'status']);
        if ($account === null) {
            throw new WireError('invalid_tenant_binding', 403, 'The entitlement account is unavailable.');
        }
        $rows = $db->table('entitlements.trf_assignment_revisions as revision')->useWritePdo()
            ->join('entitlements.trf_plan_versions as version', static function ($join): void {
                $join->on('version.space_id', '=', 'revision.space_id')->on('version.id', '=', 'revision.plan_version_id');
            })
            ->join('entitlements.trf_plans as plan', static function ($join): void {
                $join->on('plan.space_id', '=', 'version.space_id')->on('plan.id', '=', 'version.plan_id');
            })->where('revision.space_id', $grant->spaceId)
            ->whereRaw('revision.subject_key = (?::jsonb)::text', [(new Ref('flexcrm', 'account', $grant->accountId))->key()])
            ->whereNull('revision.service_context')->whereRaw('revision.valid @> ?::timestamptz AND revision.known @> ?::bigint', [
                CatalogStore::timestamp($time), $epoch,
            ])->selectRaw('revision.slot, plan.plan_key, version.version, lower(revision.valid) starts_at, upper(revision.valid) ends_at')
            ->get();
        $slots = [];
        foreach ($rows as $row) {
            $slot = $row->slot === 'plan' ? 'base:plan' : $row->slot;
            if (isset($slots[$slot])) {
                throw new WireError('entitlement_unverifiable', 403, 'Multiple assignments cover the same slot.');
            }
            $slots[$slot] = [
                'state' => 'active', 'plan_version' => str_replace(':', '.', $row->plan_key).'@'.$row->version,
                'effective_from' => (new DateTimeImmutable($row->starts_at))->format(DATE_ATOM),
                'effective_until' => $row->ends_at === null ? null : (new DateTimeImmutable($row->ends_at))->format(DATE_ATOM),
            ];
        }
        $billing = match ($account->status) {
            'archiving' => 'archived_export_only',
            'suspended' => 'read_only_suspended',
            default => 'active',
        };

        return new SnapshotPolicy($billing, 'none', $account->org_mode, null, $slots, $features, $limits);
    }

    private function connection(object $tx): PostgresConnection
    {
        if (!$tx instanceof PostgresConnection) {
            throw new LogicException('Tariffler snapshot policy requires a PostgreSQL connection.');
        }

        return $tx;
    }
}
