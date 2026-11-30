<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use Brick\Math\BigInteger;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;

final readonly class OrgLocalPolicy
{
    public function __construct(private PgConnectionResolver $connections) {}

    public function assertHolding(string $account): void
    {
        $snapshot = $this->snapshot($account);
        if (($snapshot['features']['org.holding_mode'] ?? null) !== true) {
            throw new OrgProblem('tariff_feature_disabled', 403);
        }
    }

    public function consumeDepartment(string $account): void
    {
        $limit = $this->limit($account, 'org.departments.max');
        $row = $this->connections->connection()->selectOne(
            "SELECT access.consume_entity_quota_v1('org.department.create', 'org.departments.active', 1, CAST(? AS numeric(38,0))) AS consumed",
            [$limit],
            false,
        );
        if ($row === null || $row->consumed === null) {
            throw new OrgProblem('quota_authority_unavailable', 503, true);
        }
    }

    public function limit(string $account, string $metric): ?string
    {
        $limits = $this->snapshot($account)['limits'] ?? [];
        if (!array_key_exists($metric, $limits)) {
            throw new OrgProblem('entitlement_snapshot_unavailable', 503, true);
        }
        $value = $limits[$metric];
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $value) !== 1) {
            throw new OrgProblem('entitlement_snapshot_unavailable', 503, true);
        }

        return (string) BigInteger::of($value);
    }

    private function snapshot(string $account): array
    {
        $payload = $this->connections->connection()->table('org.org_entitlement_cache')->where('id', 1)
            ->where('account_id', $account)->whereRaw('expires_at > pg_catalog.clock_timestamp()')
            ->sharedLock()->value('payload_json');
        if (!is_string($payload)) {
            throw new OrgProblem('entitlement_snapshot_stale', 503, true);
        }

        return json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
    }
}
