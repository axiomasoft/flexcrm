<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotExportService;
use FlexCrm\Modules\Entitlements\Contracts\AccountEntitlementSeeder;
use FlexCrm\Modules\Entitlements\Contracts\ProvisioningPayment;
use FlexCrm\Modules\Entitlements\Domain\Limit;
use FlexCrm\Modules\Entitlements\Domain\Problems\EntitlementsProblems;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\PolicyEpochPublisher;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\SnapshotStore;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\TarifflerAssignmentCommands;
use Illuminate\Database\PostgresConnection;
use RuntimeException;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CommandJournal;

final readonly class TarifflerAccountEntitlementSeeder implements AccountEntitlementSeeder
{
    public function __construct(
        private CentralDatabase $database,
        private TariffCatalog $catalog,
        private SnapshotStore $store,
        private TarifflerAssignmentCommands $commands,
        private SnapshotExportService $snapshots,
        private PolicyEpochPublisher $publisher,
        private SnapshotAuthorityGrants $grants,
        private string $spaceId,
        private ?ProvisioningPayment $payment = null,
    ) {}

    public function reserve(string $operationId, string $accountId, string $inputHash, array $entitlements): void
    {
        $mode = $entitlements['funding_mode'] ?? null;
        if ($mode !== 'pre_billing_stub' && ($mode !== 'billium_ar' || $this->payment === null)) {
            throw EntitlementsProblems::fundingModeUnavailable();
        }
        $db = $this->connection($operationId, $accountId);
        $db->selectOne(
            'SELECT entitlements.initialize_snapshot_authority(?::uuid, ?::uuid, ?::uuid)',
            [$this->spaceId, $operationId, $accountId],
            false,
        );
        $grant = $this->grant($operationId, $accountId);
        $this->snapshots->mutate($grant, function (PostgresConnection $db, Closure $write) use ($operationId, $accountId, $inputHash, $entitlements): void {
            $from = $this->intent($db, $operationId, $accountId, ['RECEIVED', 'QUOTA_RESERVED']);
            $stored = $db->table('provisioning.cp_provisioning_sagas')->where('operation_id', $operationId)
                ->where('account_id', $accountId)
                ->selectRaw("pg_catalog.encode(input_hash, 'hex') AS hash, signup_key, payload_json->>'command' AS command")->first();
            if ($stored === null || !hash_equals('jcs-sha256-v1:'.$stored->hash, $inputHash)) {
                throw new RuntimeException('Provisioning entitlement input disagrees with the stored command.');
            }
            $expected = json_decode($stored->command, true, flags: JSON_THROW_ON_ERROR)['entitlements'];
            if ($expected['funding_mode'] !== $entitlements['funding_mode']
                || $expected['base_plan_version'] !== $entitlements['base_plan_version']
                || $expected['vertical_slots'] !== $entitlements['vertical_slots']
                || ($expected['addon_slots'] ?? []) !== $entitlements['addon_slots']
                || $expected['quota_overrides'] !== $entitlements['quota_overrides']) {
                throw new RuntimeException('Entitlement terms differ from the admitted command.');
            }
            if ($expected['funding_mode'] === 'billium_ar'
                && $this->payment?->confirmed($accountId, $stored->signup_key, $inputHash) !== true) {
                throw EntitlementsProblems::fundingModeUnavailable('The admitted payment could not be confirmed.');
            }
            $assignments = $this->assign($db, $operationId, $entitlements, $accountId, $from);
            $this->override($db, $operationId, $entitlements, $accountId, $from, $assignments);
            $write();
        });
    }

    public function snapshot(string $operationId, string $accountId): array
    {
        $db = $this->connection($operationId, $accountId);
        $this->intent($db, $operationId, $accountId, ['POST_CLONE_HARDENED'], lock: false);
        try {
            $snapshot = $this->snapshots->read($this->spaceId, $accountId);
        } catch (WireError|DomainProblem $error) {
            if ($error->errorCode !== 'entitlement_snapshot_stale' && $error->errorCode !== 'entitlements.snapshot_stale') {
                throw $error;
            }
            $snapshot = $this->snapshots->export(
                $this->grant($operationId, $accountId),
                commit: function (PostgresConnection $db, Closure $write) use ($operationId, $accountId) {
                    $this->intent($db, $operationId, $accountId, ['POST_CLONE_HARDENED']);

                    return $write();
                },
            );
        }
        if ($snapshot->claims()->policy_epoch !== 1) {
            throw new RuntimeException('Tenant initialization requires the first entitlement epoch.');
        }

        return $snapshot->provisioningFields();
    }

    public function release(string $operationId, string $accountId): void
    {
        $db = $this->connection($operationId, $accountId);
        $db->transaction(function () use ($db, $operationId, $accountId): void {
            $this->store->lockAccount($db, $accountId, null);
            $from = $this->intent($db, $operationId, $accountId, ['COMPENSATING', 'FAILED_COMPENSATED']);
            $this->store->nativeEpoch($db, $this->spaceId, lock: true, mutation: true);
            $snapshot = $this->store->latest($db, $this->spaceId, $accountId);
            $actor = new Ref('flexcrm', 'service', 'provisioning');
            $source = new Ref('flexcrm', 'saga', $operationId);
            $account = new Ref('flexcrm', 'account', $accountId);
            $prefix = 'provision:'.$operationId.':';
            foreach ([
                ['trf_overrides as rev', 'rev.override_key', 'rev.target_key', true],
                ['trf_assignment_revisions as rev', 'assignment.assignment_key', 'rev.subject_key', false],
            ] as [$table, $key, $scope, $override]) {
                $query = $db->table('entitlements.'.$table)->where('rev.space_id', $this->spaceId)
                    ->where($key, 'like', $prefix.'%')->whereRaw("$scope = (?::jsonb)::text", [$account->key()])
                    ->whereRaw('upper_inf(rev.known)')->groupBy($key)
                    ->selectRaw("$key as key, max(rev.revision) as revision");
                if (!$override) {
                    $query->join('entitlements.trf_assignments as assignment', static function ($join): void {
                        $join->on('assignment.space_id', '=', 'rev.space_id')->on('assignment.id', '=', 'rev.assignment_id');
                    });
                }
                foreach ($query->get() as $row) {
                    $this->commands->revoke(
                        $db, $this->spaceId, $row->key, $from, (int) $row->revision, $row->key.':release', $actor, $source,
                        'provisioning_compensated', $override,
                    );
                }
            }
            if ($snapshot !== null) {
                $outbox = $this->store->invalidate($db, $this->spaceId, $accountId, CommandJournal::now($db));
                $this->publisher->afterCommit($db, $outbox);
            }
        });
    }

    private function grant(string $operation, string $account): AuthorityGrant
    {
        $grant = $this->grants->forProvisioning($operation, $account);
        if ($grant->accountId !== $account || $grant->spaceId !== $this->spaceId) {
            throw new RuntimeException('Provisioning entitlement proof does not match its durable intent.');
        }

        return $grant;
    }

    /**
     * @param  array<string, mixed>  $entitlements
     * @return array<string, string>
     */
    private function assign(
        PostgresConnection $db,
        string $operationId,
        array $entitlements,
        string $account,
        DateTimeImmutable $from,
    ): array {
        [$base, $requestedVersion] = array_pad(explode('@', (string) ($entitlements['base_plan_version'] ?? ''), 2), 2, '1');
        $base = $base === 'holding_enterprise' ? 'enterprise' : $base;
        $number = $requestedVersion === '2026-01' ? '1' : $requestedVersion;
        if (!in_array($base, ['solo', 'smb_pro', 'enterprise'], true) || !ctype_digit($number) || (int) $number < 1) {
            throw new RuntimeException('Provisioning requested an unknown base plan version.');
        }
        $slots = ['base:plan' => $base];
        foreach ([...($entitlements['vertical_slots'] ?? []), ...($entitlements['addon_slots'] ?? [])] as $slot) {
            $slots[$slot] = isset($this->catalog->versions[$slot.'_'.$base]) ? $slot.'_'.$base : $slot;
        }
        $assignments = [];
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $source = new Ref('flexcrm', 'saga', $operationId);
        foreach ($slots as $slot => $code) {
            if (($this->catalog->versions[$code]->slot ?? null) !== $slot) {
                throw new RuntimeException('Provisioning requested an unknown tariff slot.');
            }
            $version = $db->table('entitlements.trf_plan_versions as v')->join('entitlements.trf_plans as p', static function ($join): void {
                $join->on('p.space_id', '=', 'v.space_id')->on('p.id', '=', 'v.plan_id');
            })->where('p.space_id', $this->spaceId)->where('p.plan_key', $code)->whereNull('p.retired_at')
                ->where('v.version', $slot === 'base:plan' ? (int) $number : 1)->where('v.state', 'published')->value('v.id');
            if (!is_string($version)) {
                throw new RuntimeException('Requested tariff plan version is not published.');
            }
            $key = 'provision:'.$operationId.':'.$slot;
            $assignments[$version] = $this->commands->assign(
                $db, $this->spaceId, $account, $key, $slot === 'base:plan' ? 'plan' : $slot, $version, $from,
                match (true) {
                    str_starts_with($slot, 'app:') => 200,
                    str_starts_with($slot, 'addon:') => 300,
                    default => 100,
                }, 0, $key, $actor, $source,
            );
        }

        return $assignments;
    }

    /**
     * @param  array<string, mixed>  $entitlements
     * @param  array<string, string>  $assignments
     */
    private function override(
        PostgresConnection $db,
        string $operationId,
        array $entitlements,
        string $account,
        DateTimeImmutable $from,
        array $assignments,
    ): void {
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $source = new Ref('flexcrm', 'saga', $operationId);
        foreach ($entitlements['quota_overrides'] ?? [] as $name => $raw) {
            $limit = $raw === null ? null : Limit::decimal($raw);
            $feature = $this->catalog->featureKey((string) $name);
            $terms = $db->table('entitlements.trf_plan_terms')->where('space_id', $this->spaceId)
                ->whereIn('version_id', array_keys($assignments))->where('feature_key', $feature)->get(['version_id', 'feature_id'])
                ->keyBy('version_id');
            $ordered = array_intersect_key(array_reverse($assignments, preserve_keys: true), $terms->all());
            $version = array_key_first($ordered);
            if ($version === null) {
                throw new RuntimeException('Provisioning requested a quota override with no assigned tariff term.');
            }
            $key = 'provision:'.$operationId.':quota:'.$feature;
            $this->commands->override(
                $db, $this->spaceId, $account, $key, $terms[$version]->feature_id, $ordered[$version], $from, $limit, $key, $actor, $source,
            );
        }
    }

    /** @param list<string> $states */
    private function intent(PostgresConnection $db, string $operation, string $account, array $states, bool $lock = true): DateTimeImmutable
    {
        $query = $db->table('provisioning.cp_provisioning_sagas')->useWritePdo()->where('operation_id', $operation)
            ->where('account_id', $account)->whereIn('state', $states);
        if ($lock) {
            $query->lock('for update nowait');
        }
        $saga = $query->first(['created_at']);
        if ($saga === null) {
            throw new RuntimeException('The entitlement action does not match a durable provisioning intent.');
        }

        return new DateTimeImmutable($saga->created_at);
    }

    private function connection(string $operation, string $account): PostgresConnection
    {
        $db = $this->database->verifiedControlPlane();
        if ($db !== CentralConnection::database()) {
            throw new RuntimeException('Provisioning requires the verified Tariffler connection.');
        }
        if (preg_match(WireContext::UUID_V7, $operation) !== 1 || preg_match(WireContext::UUID_V7, $account) !== 1
            || TransactionState::isOpen($db) || $db->getConfig('username') !== 'cp_worker') {
            throw new RuntimeException('Provisioning entitlement work requires a verified worker in Tx0.');
        }

        return $db;
    }
}
