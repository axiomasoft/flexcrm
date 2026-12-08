<?php

declare(strict_types=1);

namespace App\Tenancy;

use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantContextSwitchException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Server\WireCall;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use PDO;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Configuration\TenantOptions;
use WeakMap;

final readonly class FlexCrmTenantSqlTransaction
{
    public function __construct(
        private Container $app,
        private DatabaseManager $database,
        private TenantRuntime $runtime,
        private TenantSqlGuard $guard,
        private TenantOptions $options,
    ) {}

    public function run(callable $fn, ?IsolationLevel $isolation = null): mixed
    {
        /** @var WeakMap<ScopeContext, ActiveScopeFrame> $verifiedFrames */
        static $verifiedFrames = new WeakMap();

        $context = $this->runtime->current()->context;
        $scope = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;
        if (!$scope instanceof ActiveScopeFrame || $context != $scope->isolation
            || !UuidV7::isValid($context->identity->id)) {
            throw new ContextDenied();
        }

        $connection = $this->database->connection('tenant');
        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        $call = $request instanceof Request ? $request->attributes->get(WireCall::class) : null;
        if ($call instanceof WireCall) {
            $work = $fn;
            $fn = static function ($db) use ($call, $work): mixed {
                $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
                    [(string) $call->deadline->statementTimeoutMs()], false);
                $result = $work($db);
                if ($db->transactionLevel() === 1) {
                    $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
                        [(string) $call->deadline->statementTimeoutMs()], false);
                }

                return $result;
            };
        }

        $activeContext = $this->guard->activeContextOrNull($connection);
        if ($activeContext !== null) {
            $rootFrame = $verifiedFrames[$activeContext] ?? null;
            if ($rootFrame !== null && $rootFrame != $scope) {
                throw new TenantContextSwitchException('Cannot switch tenant scope inside an open CRM transaction.');
            }
            // Reuse vertical access computed at entry. Other transaction owners supply their own kernel context.
            $nestedContext = $rootFrame !== null
                ? $activeContext
                : $this->buildScopeContext($scope, $activeContext->visibleScopeIds);

            return TenantSqlTransaction::run(
                $connection,
                $nestedContext,
                static fn (): mixed => $fn($connection),
                $isolation,
            );
        }

        $preResolvedEntitlements = $this->resolveVerticalEntitlementsInTx0($context->identity->id, $scope);

        return TenantSqlTransaction::run(
            $connection,
            null,
            function (ConnectionInterface $db, ScopeContext $ctx) use ($verifiedFrames, $scope, $connection, $fn): mixed {
                $verifiedFrames[$ctx] = $scope;
                try {
                    return $this->guard->within($connection, $ctx, static fn (): mixed => $fn($connection));
                } finally {
                    unset($verifiedFrames[$ctx]);
                }
            },
            $isolation,
            customInitializer: fn (PDO $pdo): array => $this->initialize($pdo, $scope, $preResolvedEntitlements),
        );
    }

    /**
     * @param array<string, array{read_allowed: bool, write_allowed: bool, state?: string}> $preResolvedEntitlements
     * @return array{context: ScopeContext, backendPid: int}
     */
    private function initialize(PDO $pdo, ActiveScopeFrame $frame, array $preResolvedEntitlements = []): array
    {
        $binding = $frame->isolation->binding;
        $scope = OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        $path = SchemaSearchPath::from($this->options->effectiveDatabaseSearchPath());
        $route = $frame->resource->route;
        $extensions = $this->extensionGucs($frame);
        $account = $frame->isolation->identity->id;

        $statement = $pdo->prepare(<<<'SQL'
            WITH binding AS MATERIALIZED (
                SELECT b.recovery_generation
                  FROM public.tenant_binding b
                 WHERE b.singleton AND b.protocol = 'tenant.binding/1' AND b.owner_id = 'tenant-postgres'
                   AND b.resource_ref = ? AND b.incarnation = ?
                   AND pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                   AND CAST(pg_catalog.current_setting('server_version_num') AS integer) / 10000 = 19
            ), ctx AS MATERIALIZED (
                SELECT pg_catalog.set_config('search_path', ?, true),
                       pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_id', ?, true) AS company_id,
                       pg_catalog.set_config('flexcrm.company_mode', ?, true) AS company_mode,
                       pg_catalog.set_config('flexcrm.actor_id', ?, true) AS actor_id,
                       pg_catalog.set_config('flexcrm.active_role_id', ?, true),
                       pg_catalog.set_config('flexcrm.active_role_slug', ?, true),
                       pg_catalog.set_config('vaulter.tenant_id', ?, true),
                       pg_catalog.set_config('flexcrm.knowkit_tenant_ulid', ?, true),
                       pg_catalog.set_config('flexcrm.actor_crm_company_id', ?, true)
                  FROM binding WHERE recovery_generation = ?
            ), visibility AS MATERIALIZED (
                SELECT org.resolve_visible_companies(
                    CAST(ctx.actor_id AS uuid), CAST(ctx.company_id AS uuid), ctx.company_mode
                ) AS company_ids
                  FROM ctx
            )
            SELECT (SELECT recovery_generation FROM binding) AS recovery_generation,
                   pg_catalog.pg_backend_pid() AS backend_pid,
                   (SELECT pg_catalog.set_config('flexcrm.visible_company_ids',
                        COALESCE(CAST(company_ids AS text), '{}'), true) FROM visibility) AS visible_company_ids
            SQL);
        if ($statement === false || !$statement->execute([
            $binding->resourceRef, $binding->incarnation, $route['database'], $route['username'],
            $path->toSetConfigValue(), $account, $scope['companyId'], $scope['companyMode'],
            $scope['actorId'], $scope['activeRoleId'], $scope['activeRoleSlug'],
            $extensions['vaulter.tenant_id'] ?? '', $extensions['flexcrm.knowkit_tenant_ulid'] ?? '',
            $extensions['flexcrm.actor_crm_company_id'] ?? '', $frame->recoveryGeneration,
        ]) || !is_array($row = $statement->fetch(PDO::FETCH_ASSOC)) || $row['recovery_generation'] === null) {
            throw new TenantBindingMismatchException('Tenant transaction binding could not be verified.');
        }

        RecoveryGenerationFence::assertMatches($frame->recoveryGeneration, $row['recovery_generation']);
        $visible = $row['visible_company_ids'];
        $ids = is_string($visible) && $visible !== '{}' ? explode(',', substr($visible, 1, -1)) : [];
        if (!in_array($scope['companyId'], $ids, true) || array_filter($ids, UuidV7::isValid(...)) !== $ids) {
            throw new ContextDenied();
        }

        $verticalGucs = $this->initializeVerticalGucs(
            pdo: $pdo,
            accountId: $account,
            actorId: $scope['actorId'],
            companyId: $scope['companyId'],
            extensions: $extensions,
            preResolvedEntitlements: $preResolvedEntitlements,
        );
        $extensions['flexcrm.active_company_id'] = $scope['companyId'];
        $extensions['flexcrm.read_verticals'] = $verticalGucs['read_verticals'];
        $extensions['flexcrm.write_verticals'] = $verticalGucs['write_verticals'];

        $rawPid = $row['backend_pid'] ?? null;
        if (is_int($rawPid) && $rawPid >= 1) {
            $backendPid = $rawPid;
        } elseif (is_string($rawPid) && ctype_digit($rawPid) && (int) $rawPid >= 1) {
            $backendPid = (int) $rawPid;
        } elseif (!array_key_exists('backend_pid', $row)) {
            $backendPid = max(1, spl_object_id($pdo));
        } else {
            $backendPid = 0;
        }

        return [
            'context' => $this->buildScopeContext($frame, $ids, $path, $extensions, $scope),
            'backendPid' => $backendPid,
        ];
    }

    /**
     * Deterministically resolves `flexcrm.read_verticals` and `flexcrm.write_verticals` CSV lists
     * from `mod.installed_apps`, `access.acc_app_seat_assignments`, and `EntitlementSnapshot v2`.
     *
     * When an installation or tariff pool is in `read_only_over_quota` / `over_quota_enforced` /
     * `suspended_readonly`, or when the actor's personal seat is `read_only_excess`, the vertical
     * slug is included ONLY in `read_verticals` and NEVER in `write_verticals`.
     *
     * @param list<array{
     *   slug: string,
     *   tariff_slot: string,
     *   companion_external_slot?: string|null,
     *   lifecycle_state: string,
     *   delivery_tier?: string
     * }> $installedApps
     * @param list<array{slot_key: string, status: string, pool_state?: string|null}> $seatAssignments
     * @param array<string, array{read_allowed: bool, write_allowed: bool, state?: string}> $entitlementStates
     * @return array{read_verticals: string, write_verticals: string}
     */
    #[\NoDiscard]
    public static function computeVerticalGucs(
        array $installedApps,
        array $seatAssignments,
        array $entitlementStates = [],
    ): array {
        /** @var array<string, list<array{status: string, pool_state: string}>> $seatsBySlot */
        $seatsBySlot = [];
        foreach ($seatAssignments as $seat) {
            $slotKey = $seat['slot_key'];
            $seatsBySlot[$slotKey][] = [
                'status' => $seat['status'],
                'pool_state' => (string) ($seat['pool_state'] ?? 'active'),
            ];
        }

        $readableStates = ['active', 'grace_over_quota', 'read_only_over_quota', 'suspended_readonly'];
        $writableStates = ['active', 'grace_over_quota'];
        $readOnlyPoolStates = ['read_only_over_quota', 'over_quota_enforced', 'suspended_readonly', 'suspended_unpaid'];

        $readSlugs = [];
        $writeSlugs = [];

        foreach ($installedApps as $app) {
            $slug = $app['slug'];
            if (preg_match('/\A[a-z][a-z0-9_]{1,30}\z/', $slug) !== 1) {
                continue;
            }
            $deliveryTier = $app['delivery_tier'] ?? 'native_vertical';
            if ($deliveryTier !== 'native_vertical') {
                continue;
            }

            $lifecycleState = $app['lifecycle_state'];
            if (!in_array($lifecycleState, $readableStates, true)) {
                continue;
            }

            $candidateSlots = [$app['tariff_slot']];
            $companion = $app['companion_external_slot'] ?? null;
            if (is_string($companion) && $companion !== '') {
                $candidateSlots[] = $companion;
            }

            $canReadViaSeat = false;
            $canWriteViaSeat = false;

            foreach ($candidateSlots as $slot) {
                $slotSeats = $seatsBySlot[$slot] ?? [];
                if ($slotSeats === []) {
                    continue;
                }

                $entState = $entitlementStates[$slot] ?? null;
                if ($entState === null || $entState['read_allowed'] !== true) {
                    continue;
                }

                foreach ($slotSeats as $seatInfo) {
                    if (!in_array($seatInfo['status'], ['active', 'read_only_excess'], true)) {
                        continue;
                    }
                    $canReadViaSeat = true;

                    $entSubState = $entState['state'] ?? 'active';
                    $entAllowsWrite = $entState['write_allowed'] === true;

                    if (
                        in_array($lifecycleState, $writableStates, true)
                        && $seatInfo['status'] === 'active'
                        && !in_array($seatInfo['pool_state'], $readOnlyPoolStates, true)
                        && !in_array($entSubState, $readOnlyPoolStates, true)
                        && $entAllowsWrite
                    ) {
                        $canWriteViaSeat = true;
                    }
                }
            }

            if ($canReadViaSeat) {
                $readSlugs[$slug] = true;
            }
            if ($canWriteViaSeat) {
                $writeSlugs[$slug] = true;
            }
        }

        $readList = array_keys($readSlugs);
        $writeList = array_keys($writeSlugs);
        sort($readList, SORT_STRING);
        sort($writeList, SORT_STRING);

        return [
            'read_verticals' => implode(',', $readList),
            'write_verticals' => implode(',', $writeList),
        ];
    }

    /**
     * Resolves `EntitlementSnapshot v2` vertical slot states in `Tx0` strictly BEFORE opening `Tx1` (`S04`).
     * Returns an immutable scalar map; fails closed (`[]`) when `TariffGatePort` is unbound.
     *
     * @return array<string, array{read_allowed: bool, write_allowed: bool, state?: string}>
     */
    private function resolveVerticalEntitlementsInTx0(string $accountId, ActiveScopeFrame $frame): array
    {
        /** @var array<string, array{read_allowed: bool, write_allowed: bool, state?: string}> $resolved */
        $resolved = [];

        $preAttached = $frame->resource->options['vertical_entitlements'] ?? null;
        if (is_array($preAttached)) {
            foreach ($preAttached as $slotKey => $state) {
                if (is_string($slotKey) && is_array($state)) {
                    $entry = [
                        'read_allowed' => (bool) ($state['read_allowed'] ?? false),
                        'write_allowed' => (bool) ($state['write_allowed'] ?? false),
                    ];
                    if (isset($state['state']) && is_string($state['state'])) {
                        $entry['state'] = $state['state'];
                    }
                    $resolved[$slotKey] = $entry;
                }
            }
        }

        if (!$this->app->bound(TariffGatePort::class)) {
            return $resolved;
        }

        $candidateSlots = $this->collectCandidateVerticalSlotsInTx0($frame);
        if ($candidateSlots === []) {
            return $resolved;
        }

        /** @var TariffGatePort $gate */
        $gate = $this->app->make(TariffGatePort::class);
        $gate->withinRequest(static function (TariffGatePort $scopedGate) use ($accountId, $candidateSlots, &$resolved): void {
            foreach ($candidateSlots as $slotKey) {
                if (isset($resolved[$slotKey])) {
                    continue;
                }
                try {
                    $resolved[$slotKey] = [
                        'read_allowed' => $scopedGate->hasFeature($accountId, $slotKey, false),
                        'write_allowed' => $scopedGate->hasFeature($accountId, $slotKey, true),
                    ];
                } catch (\Throwable) {
                    $resolved[$slotKey] = [
                        'read_allowed' => false,
                        'write_allowed' => false,
                    ];
                }
            }
        });

        return $resolved;
    }

    /**
     * @return list<string>
     */
    private function collectCandidateVerticalSlotsInTx0(ActiveScopeFrame $frame): array
    {
        /** @var array<string, true> $slots */
        $slots = [];

        $optSlots = $frame->resource->options['vertical_slots'] ?? null;
        if (is_array($optSlots)) {
            foreach ($optSlots as $slot) {
                if (is_string($slot) && $slot !== '') {
                    $slots[$slot] = true;
                }
            }
        }

        $verticalRegistryIface = 'FlexCrm\\Modules\\VerticalHost\\Domain\\Contracts\\VerticalRegistry';
        if ($this->app->bound($verticalRegistryIface)) {
            $registry = $this->app->make($verticalRegistryIface);
            if (is_object($registry) && method_exists($registry, 'allManifests')) {
                /** @var iterable<array<string, mixed>> $manifests */
                $manifests = $registry->allManifests();
                foreach ($manifests as $manifest) {
                    if (is_string($manifest['tariff_slot'] ?? null) && $manifest['tariff_slot'] !== '') {
                        $slots[$manifest['tariff_slot']] = true;
                    }
                    if (is_string($manifest['companion_external_slot'] ?? null) && $manifest['companion_external_slot'] !== '') {
                        $slots[$manifest['companion_external_slot']] = true;
                    }
                }
            }
        }

        if ($this->app->bound('config')) {
            $configRepo = $this->app->make('config');
            if (is_object($configRepo) && method_exists($configRepo, 'get')) {
                $cfgSlots = $configRepo->get('verticals.slots', []);
                if (is_array($cfgSlots)) {
                    foreach ($cfgSlots as $slot) {
                        if (is_string($slot) && $slot !== '') {
                            $slots[$slot] = true;
                        }
                    }
                }
            }
        }

        return array_keys($slots);
    }

    /**
     * @param array<string, ?string> $extensions
     * @param array<string, array{read_allowed: bool, write_allowed: bool, state?: string}> $preResolvedEntitlements
     * @return array{read_verticals: string, write_verticals: string}
     */
    private function initializeVerticalGucs(
        PDO $pdo,
        string $accountId,
        string $actorId,
        string $companyId,
        array $extensions,
        array $preResolvedEntitlements = [],
    ): array {
        $regCheck = $pdo->query(
            "SELECT pg_catalog.to_regclass('mod.installed_apps') IS NOT NULL"
            ." AND pg_catalog.to_regclass('access.acc_app_seat_assignments') IS NOT NULL AS has_vertical_tables",
        );
        if ($regCheck === false) {
            return [
                'read_verticals' => (string) ($extensions['flexcrm.read_verticals'] ?? ''),
                'write_verticals' => (string) ($extensions['flexcrm.write_verticals'] ?? ''),
            ];
        }
        $hasTablesRow = $regCheck->fetch(PDO::FETCH_ASSOC);
        $hasVerticalTables = is_array($hasTablesRow)
            && in_array($hasTablesRow['has_vertical_tables'] ?? false, [true, 1, '1', 't'], true);

        $readCsv = (string) ($extensions['flexcrm.read_verticals'] ?? '');
        $writeCsv = (string) ($extensions['flexcrm.write_verticals'] ?? '');

        if ($hasVerticalTables) {
            $appsStmt = $pdo->prepare(<<<'SQL'
                SELECT slug, tariff_slot, companion_external_slot, lifecycle_state, delivery_tier
                  FROM mod.installed_apps
                 WHERE account_id = ? AND delivery_tier = 'native_vertical'
                SQL);
            $installedApps = [];
            if ($appsStmt !== false && $appsStmt->execute([$accountId])) {
                /** @var list<array<string, mixed>> $appRows */
                $appRows = $appsStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($appRows as $r) {
                    $installedApps[] = [
                        'slug' => (string) ($r['slug'] ?? ''),
                        'tariff_slot' => (string) ($r['tariff_slot'] ?? ''),
                        'companion_external_slot' => isset($r['companion_external_slot']) ? (string) $r['companion_external_slot'] : null,
                        'lifecycle_state' => (string) ($r['lifecycle_state'] ?? ''),
                        'delivery_tier' => (string) ($r['delivery_tier'] ?? 'native_vertical'),
                    ];
                }
            }

            $seatsStmt = $pdo->prepare(<<<'SQL'
                SELECT a.slot_key, a.status, COALESCE(c.pool_state, 'active') AS pool_state
                  FROM access.acc_app_seat_assignments a
                  LEFT JOIN access.acc_seat_pool_caps c
                    ON c.account_id = a.account_id AND c.slot_key = a.slot_key
                 WHERE a.account_id = ? AND a.user_id = ? AND a.status IN ('active', 'read_only_excess')
                SQL);
            $seatAssignments = [];
            if ($seatsStmt !== false && $seatsStmt->execute([$accountId, $actorId])) {
                /** @var list<array<string, mixed>> $seatRows */
                $seatRows = $seatsStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($seatRows as $s) {
                    $seatAssignments[] = [
                        'slot_key' => (string) ($s['slot_key'] ?? ''),
                        'status' => (string) ($s['status'] ?? ''),
                        'pool_state' => (string) ($s['pool_state'] ?? 'active'),
                    ];
                }
            }

            $computed = self::computeVerticalGucs($installedApps, $seatAssignments, $preResolvedEntitlements);
            $readCsv = $computed['read_verticals'];
            $writeCsv = $computed['write_verticals'];
        }

        $gucStmt = $pdo->prepare(<<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                   pg_catalog.set_config('flexcrm.read_verticals', ?, true),
                   pg_catalog.set_config('flexcrm.write_verticals', ?, true)
            SQL);
        if ($gucStmt === false || !$gucStmt->execute([$companyId, $readCsv, $writeCsv])) {
            throw new TenantBindingMismatchException('Unable to initialize local vertical GUC context.');
        }

        return [
            'read_verticals' => $readCsv,
            'write_verticals' => $writeCsv,
        ];
    }

    /**
     * @param list<string> $visibleIds
     * @param array<string, ?string>|null $extensions
     * @param array{companyId: string, companyMode: string, actorId: string, activeRoleId: string, activeRoleSlug: string}|null $decodedScope
     */
    private function buildScopeContext(
        ActiveScopeFrame $frame,
        array $visibleIds,
        ?SchemaSearchPath $path = null,
        ?array $extensions = null,
        ?array $decodedScope = null,
    ): ScopeContext {
        $binding = $frame->isolation->binding;
        $scope = $decodedScope ?? OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        $resolvedPath = $path ?? SchemaSearchPath::from($this->options->effectiveDatabaseSearchPath());
        $resolvedExtensions = $extensions ?? $this->extensionGucs($frame);

        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: $frame->isolation->identity->id,
            incarnation: $binding->incarnation,
            scopeId: $scope['companyId'],
            scopeMode: ScopeMode::from($scope['companyMode']),
            visibleScopeIds: $visibleIds,
            actorId: $scope['actorId'],
            activeRoleId: $scope['activeRoleId'],
            searchPath: $resolvedPath,
            extensionGucs: $resolvedExtensions,
            activeRoleSlug: $scope['activeRoleSlug'],
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($binding->resourceRef, $binding->incarnation, $frame->recoveryGeneration),
        );
    }

    /** @return array<string, ?string> */
    private function extensionGucs(ActiveScopeFrame $frame): array
    {
        $values = $frame->resource->options['transaction_gucs'] ?? [];
        if (!is_array($values) || array_diff(array_keys($values), [
            'vaulter.tenant_id',
            'flexcrm.knowkit_tenant_ulid',
            'flexcrm.actor_crm_company_id',
            'flexcrm.active_company_id',
            'flexcrm.read_verticals',
            'flexcrm.write_verticals',
        ]) !== []) {
            throw new ContextDenied();
        }
        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }
            if (!is_string($value) || !match ($name) {
                'flexcrm.knowkit_tenant_ulid' => preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value) === 1,
                'flexcrm.read_verticals', 'flexcrm.write_verticals' => $value === ''
                    || preg_match('/\A[a-z][a-z0-9_]{1,30}(?:,[a-z][a-z0-9_]{1,30})*\z/', $value) === 1,
                default => UuidV7::isValid($value),
            }) {
                throw new ContextDenied();
            }
        }

        return $values;
    }
}
