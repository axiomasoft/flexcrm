<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use App\Tenancy\OrgScopeExtensionDecoder;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Tenancy\TenantBindingAdapter;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Testing\TestGuardConfig;
use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\Modules\OrgStructure\Infrastructure\OrgStructureServiceProvider;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PDO;
use RuntimeException;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Laravel\Http\ContextRequestBoundary;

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
        $guardConfig->assertEnvironmentAndHost(DirectPdoRlsProbe::envOr('DB_HOST', '127.0.0.1'));
        $app = ProvisionSimTeardown::bootControlPlane($this->rootPath);
        $cpDb = $app->make('db')->connection('control_plane');
        $account = ProvisionSimTeardown::account($cpDb, $accountId);
        if ($account->status !== 'active' || $account->account_status !== 'active' || $account->route_state !== 'active') {
            throw new RuntimeException('Verification requires an active simulation account.');
        }

        $dbName = $account->database_name;
        ProvisionSimTeardown::assertAccountTarget($guardConfig, $dbName);
        $host = ProvisionSimTeardown::clusterHost($app, $cpDb, $guardConfig, $account->cluster_id);
        $cloner = $app->make(TenantDatabaseCloner::class);
        ProvisionSimTeardown::assertPhysicalCluster($cloner, $cloner->management($account->cluster_id), $account);
        $cluster = $app->make('config')->get('provisioning.clusters.'.$account->cluster_id);
        $sslmode = $cluster['sslmode'] ?? 'verify-full';
        $runtimeUser = $cluster['runtime']['username'];
        $runtimePass = $cluster['runtime']['password'];

        $maintenance = $cloner->tenant($account, 'maintenance');
        $catalog = (new CatalogVerifier(new GrantsApplier($this->rootPath)))->verify(
            $maintenance,
            'account',
            expectedRefRegex: '/\Aaccount:'.preg_quote($accountId, '/').'\z/',
        );

        $publicExtraObjects = $this->countPublicExtraObjects($maintenance);
        $assertions = array_column($catalog['assertions'], 'passed', 'gate');
        $bindingVerified = $this->verifyBinding($maintenance, $account)
            && ($assertions['V3'] ?? false) === true;
        $probeContext = $this->loadProbeContext($maintenance, $accountId, $account->owner_identity_id);
        $maintenance = null;

        $rlsResult = $this->rlsProbe->probeDatabase($dbName, [
            'host' => $host,
            'port' => 5432,
            'sslmode' => $sslmode,
            'runtime_username' => $runtimeUser,
            'runtime_password' => $runtimePass,
            'migrator_username' => 'crm_core_migrator',
            'migrator_password' => DirectPdoRlsProbe::resolveRolePassword('crm_core_migrator', ProvisionSimTeardown::fallbackPassword()),
        ], $probeContext);

        $idempotency = $this->verifySignupKeySemantics($app, (string) ($account->saga['command'] ?? ''), $accountId);
        $signer = ProvisionSimRunner::simulationSigner();
        $token = $signer->seal($signer->prepare(), 'provision-sim-owner+jwt', [
            'sub' => $account->owner_identity_id, 'aud' => $accountId, 'exp' => time() + 45,
        ]);
        $company = $account->saga['receipt']['primary_company_id'];
        $request = $this->tenantRead($cpDb, $account, $cluster, $company, $probeContext['org_epoch'], $token,
            static function (string $credential) use ($signer, $account): array {
                $claims = $signer->open($credential, 'provision-sim-owner+jwt');
                if ($claims['sub'] !== $account->owner_identity_id || $claims['aud'] !== $account->account_id
                    || $claims['exp'] <= time()) {
                    throw new RuntimeException('Invalid simulation owner credential.');
                }

                return $claims;
            });
        $cpHotpathQueries = $request['cp_queries'];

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
            && $idempotency['idempotent_replay']
            && $idempotency['conflict_409']
            && $request['status'] === 200
            && array_column($request['body']['data'] ?? [], 'id') === [$company]
            && $cpHotpathQueries === 0;

        return [
            'ok' => $ok,
            'account_id' => $accountId,
            'db_name' => $dbName,
            'is_sim_resource' => true,
            'public_extra_objects' => $publicExtraObjects,
            'rls_leaks' => $rlsLeaks,
            'binding_verified' => $bindingVerified,
            'initplan_verified' => $initPlanVerified,
            'index_scan_verified' => (bool) $rlsResult['index_scan_verified'],
            'cp_hotpath_queries' => $cpHotpathQueries,
            'tenant_read_status' => $request['status'],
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

    private function verifyBinding(PDO $pdo, object $account): bool
    {
        $row = $pdo->query(
            'SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation, pg_catalog.current_database() AS db_name FROM public.tenant_binding'
        )->fetchAll(PDO::FETCH_ASSOC);

        if (count($row) !== 1) {
            return false;
        }
        $binding = $row[0];

        return ($binding['singleton'] === true || $binding['singleton'] === 't' || $binding['singleton'] === 1)
            && $binding['protocol'] === 'tenant.binding/1'
            && $binding['owner_id'] === 'tenant-postgres'
            && $binding['resource_ref'] === $account->resource_ref
            && $binding['db_name'] === $account->database_name
            && $binding['recovery_generation'] === $account->recovery_generation
            && $binding['incarnation'] === $account->incarnation;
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
            $orgEpoch = (int) $ownerPdo->query('SELECT hierarchy_epoch FROM org.org_tree_meta WHERE id = 1')->fetchColumn();
            $companies = $ownerPdo->query('SELECT id FROM org.org_companies WHERE deleted_at IS NULL
                ORDER BY (parent_company_id IS NOT NULL) DESC, name LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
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
            'org_epoch' => $orgEpoch,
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
        $replayed = $replayReceipt->toArray();
        $idempotentOk = $replayReceipt->completed()
            && $replayed['replayed'] === true && ($replayed['account_id'] ?? null) === $expectedAccountId;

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

    /**
     * Dispatches the CRM read through its normal route, tenant boundary and transaction runner.
     * The caller supplies the simulation's credential verifier at the server-side admission boundary.
     * @return array{status: int, body: array, cp_queries: int}
     */
    public function tenantRead(
        Connection $cpDb, object $account, array $cluster, string $companyId, int $orgEpoch,
        string $credential, callable $authenticate, ?string $roleId = null, string $roleSlug = 'owner',
    ): array {
        $autoload = $this->rootPath.'/apps/crm-core/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        $previous = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $cpWasLogging = $cpDb->logging();
        $cpBefore = count($cpDb->getQueryLog());

        try {
            $crm = require $this->rootPath.'/apps/crm-core/bootstrap/app.php';
            [$signed, $publicKey] = self::signRoute($account, $cluster['direct_host']);
            $crm->booting(static function (Application $crm) use ($cluster, $publicKey): void {
                $crm->instance(TenantBindingAdapter::class, new TenantBindingAdapter(['provision-sim' => $publicKey]));
                $crm->make('config')->set([
                    'app.key' => 'base64:'.base64_encode(random_bytes(32)),
                    'cache.default' => 'array',
                    'cache.stores.central' => ['driver' => 'array'],
                    'database.connections.pgsql.username' => 'crm_core_runtime',
                    'database.connections.tenant_http.password' => $cluster['runtime']['password'],
                    'database.connections.tenant_http.sslmode' => $cluster['sslmode'] ?? 'verify-full',
                ]);
            });
            $crm->make(ConsoleKernel::class)->bootstrap();
            if (!$crm->getProvider(OrgStructureServiceProvider::class)) {
                $crm->register(OrgStructureServiceProvider::class);
            }
            $crm->make('config')->set('database.connections.control_plane', $cpDb->getConfig());
            $crm->make('cache')->store('central')->put('tenant-route:v1:'.$account->account_id, [
                'state' => 'active', 'resource_ref' => $account->resource_ref,
                'incarnation' => $account->incarnation, 'route_revision' => $account->route_revision,
                'recovery_generation' => $account->recovery_generation, 'signed_route' => $signed,
            ]);

            $roleId ??= UuidV7::generate();
            $crm->instance('crm.tenancy.http_admission', static function (Request $request) use (
                $account, $companyId, $orgEpoch, $authenticate, $roleId, $roleSlug,
            ): Selection {
                $claims = $authenticate($request->bearerToken() ?? '');
                $actor = $claims['sub'];
                $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
                    $account->account_id, $companyId, $actor, $roleId, 'assertion', $claims['jti'],
                    $claims['acc_rev_epoch'] ?? 1, $claims['pol_epoch'] ?? 1, $orgEpoch, ['org.company.view'],
                ));

                return Selection::tenant(
                    new IsolationIdentity('account', $account->account_id), new ProfileRef('laravel-pg-database', 1),
                    [new ExtensionRef(OrgScopeExtensionDecoder::TYPE, 1, true, [
                        'companyId' => $companyId, 'companyMode' => 'scoped', 'actorId' => $actor,
                        'activeRoleId' => $roleId, 'activeRoleSlug' => $roleSlug, 'orgEpoch' => (string) $orgEpoch,
                    ])],
                    new BindingExpectation($account->resource_ref, $account->incarnation, $account->route_revision),
                );
            });
            $cpQueries = 0;
            $crm->make('events')->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$cpQueries, $cpDb): void {
                if (in_array($event->connectionName, ['central', 'control_plane', 'tenant_pg_catalog'], true)
                    || $event->connection->getDatabaseName() === $cpDb->getDatabaseName()) {
                    ++$cpQueries;
                }
            });
            $cpDb->enableQueryLog();
            $kernel = $crm->make(HttpKernel::class);
            $request = Request::create('/api/v1/org/companies', server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$credential,
            ]);
            // Resolve the response synchronously so the query audit includes the tenant frame.
            $kernel->setGlobalMiddleware(array_values(array_diff($kernel->getGlobalMiddleware(), [ContextRequestBoundaryMiddleware::class])));
            $response = $crm->make(ContextRequestBoundary::class)->handle($request, $kernel);
            $kernel->terminate($request, $response);

            return [
                'status' => $response->getStatusCode(),
                'body' => json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR),
                'cp_queries' => $cpQueries + count($cpDb->getQueryLog()) - $cpBefore,
            ];
        } finally {
            if (!$cpWasLogging) {
                $cpDb->disableQueryLog();
                $cpDb->flushQueryLog();
            }
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previousFacade);
            Container::setInstance($previous);
        }
    }

    private static function signRoute(object $account, string $host): array
    {
        $route = [
            'cluster_id' => $account->cluster_id, 'database' => $account->database_name, 'host' => $host, 'port' => 5432,
            'incarnation' => $account->incarnation, 'key_id' => 'provision-sim', 'recovery_generation' => $account->recovery_generation,
            'resource_ref' => $account->resource_ref, 'route_revision' => $account->route_revision, 'expires_at' => time() + 60,
        ];
        $key = sodium_crypto_sign_keypair();
        $json = (new JcsCanonicalizer())->canonicalize(json_encode($route, JSON_THROW_ON_ERROR), zeroFloat: true);
        $route['signature'] = sodium_bin2base64(
            sodium_crypto_sign_detached("tenant-route-descriptor/v1\0".$json, sodium_crypto_sign_secretkey($key)),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );

        return [$route, sodium_bin2base64(sodium_crypto_sign_publickey($key), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)];
    }
}
