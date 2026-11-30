<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Testing\TestGuardConfig;
use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PDO;
use RuntimeException;

/**
 * Verifies provisioned simulation accounts across catalog parity (V1-V8),
 * public.tenant_binding identity, zero extra public schema objects, raw-PDO RLS/InitPlan
 * probes (crm_core_runtime + crm_core_owner), signup_key replay/409 semantics, and 0 CP hot-path queries.
 */
final class ProvisionSimVerifier
{
    public function __construct(
        private readonly string $rootPath,
        private readonly DirectPdoRlsProbe $rlsProbe = new DirectPdoRlsProbe(),
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function verify(string $accountId): array
    {
        if (!class_exists(ProvisioningWireCodec::class)) {
            require_once $this->rootPath.'/modules/control-plane/Provisioning/src/Presentation/Http/ProvisionAccountRequest.php';
        }
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $accountId) !== 1) {
            throw new RuntimeException(sprintf('Invalid UUIDv7 account_id "%s".', $accountId));
        }

        $guardConfig = TestGuardConfig::forPrefix('flexcrm');
        $runId = $guardConfig->runId();
        $dbUser = DirectPdoRlsProbe::requireEnv('DB_USERNAME');
        if ($dbUser === 'postgres') {
            throw new RuntimeException('DB_USERNAME must never default to "postgres".');
        }
        $host = DirectPdoRlsProbe::envOr('DB_HOST', '127.0.0.1');
        $port = DirectPdoRlsProbe::envOr('DB_PORT', '5432');
        $sslmode = DirectPdoRlsProbe::envOr('DB_SSLMODE', 'disable');
        $guardConfig->assertEnvironmentAndHost($host);

        $app = $this->bootControlPlane();
        $cpDb = $app->make('db')->connection('control_plane');

        $account = $cpDb->table('provisioning.cp_accounts as a')
            ->leftJoin('provisioning.tenant_pg_resources as r', 'r.account_id', '=', 'a.id')
            ->leftJoin('provisioning.cp_provisioning_sagas as s', 's.account_id', '=', 'a.id')
            ->where('a.id', $accountId)
            ->whereNull('a.deleted_at')
            ->first([
                'a.id',
                'a.owner_identity_id',
                'a.status',
                'a.is_sim_resource',
                'r.database_name as resource_db_name',
                'r.incarnation',
                's.database_name as saga_db_name',
                's.canonical_command',
            ]);

        if ($account === null) {
            throw new RuntimeException(sprintf('Active account "%s" not found in control plane.', $accountId));
        }

        $dbName = (string) ($account->resource_db_name ?: $account->saga_db_name ?: '');
        if ($dbName === '') {
            throw new RuntimeException(sprintf('Account "%s" has no resolved database_name.', $accountId));
        }
        if (preg_match($guardConfig->databasePattern('account'), $dbName) !== 1 || $guardConfig->kind($dbName, $runId) !== 'account') {
            throw new RuntimeException(sprintf('Database "%s" does not match active simulation run "%s".', $dbName, $runId));
        }

        $ownerUser = DirectPdoRlsProbe::envOr('CRM_CORE_OWNER_USERNAME', 'crm_core_owner');
        $runtimeUser = DirectPdoRlsProbe::envOr('CRM_CORE_RUNTIME_USERNAME', 'crm_core_runtime');
        $fallbackPass = getenv('TEST_PGPASSWORD') !== false ? (string) getenv('TEST_PGPASSWORD') : (getenv('DB_PASSWORD') ?: '');
        $ownerPass = DirectPdoRlsProbe::resolveRolePassword($ownerUser, $fallbackPass);
        $runtimePass = DirectPdoRlsProbe::resolveRolePassword($runtimeUser, $fallbackPass);

        $ownerPdo = DirectPdoRlsProbe::openPdo($host, $port, $dbName, $ownerUser, $ownerPass, $sslmode);

        try {
            $catalog = (new CatalogVerifier($this->rootPath))->verify(
                $ownerPdo,
                'tenant',
                isStagingBuild: false,
                expectedRefRegex: '/\Aaccount:'.preg_quote($accountId, '/').'\z/',
                sockitRlsMode: 'enforced',
            );

            $publicExtraObjects = $this->countPublicExtraObjects($ownerPdo);
            $bindingVerified = $this->verifyBinding($ownerPdo, $accountId, (int) $account->incarnation)
                && (($catalog['checks']['V3']['passed'] ?? false) === true);

            $probeContext = $this->loadProbeContext($ownerPdo, $accountId, (string) $account->owner_identity_id);
        } finally {
            $ownerPdo = null;
        }

        $rlsResult = $this->rlsProbe->probeDatabase($dbName, [
            'host' => $host,
            'port' => $port,
            'sslmode' => $sslmode,
            'runtime_username' => $runtimeUser,
            'runtime_password' => $runtimePass,
            'owner_username' => $ownerUser,
            'owner_password' => $ownerPass,
        ], $probeContext);

        $idempotency = $this->verifySignupKeySemantics($app, (string) ($account->canonical_command ?? ''), $accountId);
        $cpHotpathQueries = $this->measureControlPlaneHotpathQueries($cpDb, $host, $port, $dbName, $runtimeUser, $runtimePass, $sslmode, $accountId, (string) $account->owner_identity_id);

        $catalogViolations = (int) ($catalog['violations'] ?? 1);
        $rlsLeaks = (int) $rlsResult['rls_leaks'];
        $initPlanVerified = (bool) $rlsResult['initplan_verified'];

        $ok = ($catalog['passed'] ?? false) === true
            && $catalogViolations === 0
            && $publicExtraObjects === 0
            && $bindingVerified
            && $rlsLeaks === 0
            && $initPlanVerified
            && ($rlsResult['ok'] ?? false) === true
            && $cpHotpathQueries === 0;

        $isSimResource = in_array($account->is_sim_resource, [true, 1, '1', 't', 'true'], true);

        return [
            'ok' => $ok,
            'account_id' => $accountId,
            'db_name' => $dbName,
            'is_sim_resource' => $isSimResource,
            'public_extra_objects' => $publicExtraObjects,
            'rls_leaks' => $rlsLeaks,
            'binding_verified' => $bindingVerified,
            'initplan_verified' => $initPlanVerified,
            'index_scan_verified' => (bool) $rlsResult['index_scan_verified'],
            'cp_hotpath_queries' => $cpHotpathQueries,
            'catalog_violations' => $catalogViolations,
            'signup_key_idempotent' => $idempotency['idempotent_replay'],
            'signup_key_conflict_409' => $idempotency['conflict_409'],
            'rls_failures' => $rlsResult['failures'],
        ];
    }

    private function countPublicExtraObjects(PDO $pdo): int
    {
        $sql = <<<'SQL'
            SELECT (
                SELECT count(*)
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'public'
                   AND c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
                   AND c.relname <> 'tenant_binding'
            ) + (
                SELECT count(*)
                  FROM pg_catalog.pg_proc p
                  JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                 WHERE n.nspname = 'public'
            )
            SQL;

        return (int) $pdo->query($sql)->fetchColumn();
    }

    private function verifyBinding(PDO $pdo, string $accountId, int $expectedIncarnation): bool
    {
        $row = $pdo->query(
            'SELECT singleton, protocol, resource_ref, incarnation, pg_catalog.current_database() AS db_name FROM public.tenant_binding'
        )->fetchAll(PDO::FETCH_ASSOC);

        if (count($row) !== 1) {
            return false;
        }
        $binding = $row[0];

        return ($binding['singleton'] === true || $binding['singleton'] === 't' || $binding['singleton'] === 1)
            && $binding['protocol'] === 'tenant.binding/1'
            && $binding['resource_ref'] === 'account:'.$accountId
            && (int) $binding['incarnation'] === $expectedIncarnation;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadProbeContext(PDO $ownerPdo, string $accountId, string $ownerId): array
    {
        $ownerPdo->beginTransaction();
        try {
            $ownerPdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.actor_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'system', true)")
                ->execute([$accountId, $ownerId]);
            $companies = $ownerPdo->query('SELECT id FROM org.org_companies WHERE deleted_at IS NULL ORDER BY is_primary DESC, created_at ASC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
            $companyA = isset($companies[0]) ? (string) $companies[0] : null;
            $companyB = isset($companies[1]) ? (string) $companies[1] : null;

            $deptA = null;
            if ($companyA !== null) {
                $stmt = $ownerPdo->prepare('SELECT id FROM org.org_departments WHERE company_id = ? AND deleted_at IS NULL ORDER BY sort_order ASC LIMIT 1');
                $stmt->execute([$companyA]);
                $val = $stmt->fetchColumn();
                $deptA = is_string($val) ? $val : null;
            }
            $deptB = null;
            if ($companyB !== null) {
                $stmt = $ownerPdo->prepare('SELECT id FROM org.org_departments WHERE company_id = ? AND deleted_at IS NULL ORDER BY sort_order ASC LIMIT 1');
                $stmt->execute([$companyB]);
                $val = $stmt->fetchColumn();
                $deptB = is_string($val) ? $val : null;
            }
        } finally {
            if ($ownerPdo->inTransaction()) {
                $ownerPdo->rollBack();
            }
        }

        return [
            'account_id' => $accountId,
            'actor_id' => $ownerId,
            'company_a_id' => $companyA,
            'company_b_id' => $companyB,
            'department_a_id' => $deptA,
            'department_b_id' => $deptB,
        ];
    }

    /**
     * @return array{idempotent_replay: bool, conflict_409: bool}
     */
    private function verifySignupKeySemantics(Application $app, string $canonicalCommand, string $expectedAccountId): array
    {
        if ($canonicalCommand === '') {
            return ['idempotent_replay' => false, 'conflict_409' => false];
        }
        $handler = $app->make(ProvisionAccountHandler::class);
        $decoded = json_decode($canonicalCommand, true, flags: JSON_THROW_ON_ERROR);
        $decoded['operation_id'] = UuidV7::generate();
        $replayCanonical = ProvisioningWireCodec::canonical(json_encode($decoded, JSON_THROW_ON_ERROR));
        $replayReceipt = $handler->admit(
            ProvisioningWireCodec::fromCanonical($replayCanonical),
            '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
        );
        $idempotentOk = $replayReceipt->accountId === $expectedAccountId && $replayReceipt->completed();

        $conflict409 = false;
        $divergent = $decoded;
        $divergent['operation_id'] = UuidV7::generate();
        $divergent['account']['display_name'] = $decoded['account']['display_name'].' ConflictProbe';
        try {
            $conflictCanonical = ProvisioningWireCodec::canonical(json_encode($divergent, JSON_THROW_ON_ERROR));
            $handler->admit(
                ProvisioningWireCodec::fromCanonical($conflictCanonical),
                '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            );
        } catch (ProvisioningProblem $problem) {
            $conflict409 = $problem->status === 409 && $problem->errorCode === 'signup_key_conflict';
        }

        return ['idempotent_replay' => $idempotentOk, 'conflict_409' => $conflict409];
    }

    private function measureControlPlaneHotpathQueries(
        Connection $cpDb,
        string $host,
        string $port,
        string $dbName,
        string $runtimeUser,
        string $runtimePass,
        string $sslmode,
        string $accountId,
        string $actorId,
    ): int {
        $cpDb->flushQueryLog();
        $cpDb->enableQueryLog();
        try {
            $runtimePdo = DirectPdoRlsProbe::openPdo($host, $port, $dbName, $runtimeUser, $runtimePass, $sslmode);
            $runtimePdo->beginTransaction();
            $runtimePdo->prepare(
                "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.actor_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'holding_all', true)"
            )->execute([$accountId, $actorId]);
            $runtimePdo->query('SELECT id, name FROM org.org_companies WHERE deleted_at IS NULL')->fetchAll(PDO::FETCH_ASSOC);
            $runtimePdo->rollBack();
            $runtimePdo = null;

            return count($cpDb->getQueryLog());
        } finally {
            $cpDb->disableQueryLog();
            $cpDb->flushQueryLog();
        }
    }

    private function bootControlPlane(): Application
    {
        $app = require $this->rootPath.'/apps/control-plane/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        TenantDatabaseCloner::registerWorker($app);

        return $app;
    }
}
