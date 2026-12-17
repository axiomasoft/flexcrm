<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Infrastructure\OrgStructureServiceProvider;
use FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Tests\CrmCore\Tenancy\RuntimeTestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Throwable;

require_once dirname(__DIR__).'/Tenancy/SafeTenantRuntimeL1L2Test.php';
require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';
require_once dirname(__DIR__, 5).'/modules/crm/Organization/src/Infrastructure/OrgStructureServiceProvider.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/PostgresRoleProvisioner.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/PostgresSchemaPrivilegeBootstrapper.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/PostgresDefinerBootstrapper.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/ClusterRoleBootstrapper.php';
require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Application/Snapshot/SignedSnapshot.php';
require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Application/Snapshot/SnapshotPolicy.php';
require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Infrastructure/Snapshot/Ed25519SnapshotSigner.php';

/** Boots real routes and tenant transactions. Only admission and the outbound Wire transport are test boundaries. */
abstract class OrgHttpPostgresTestCase extends RuntimeTestCase
{
    protected const string RESOURCE = 'account:'.self::ACCOUNT;

    protected Application $app;
    protected Connection $admin;
    protected string $member;
    protected string $foreignCompany;
    protected string $foreignUser;
    protected array $departments;
    protected string $host;
    protected int $port;
    protected string $database;
    protected string $activeCompany = self::COMPANY;
    protected ?object $bindingMarker = null;
    private string $adminUser;
    private string $adminPassword;
    private GuardedPostgresProvisioner $provisioner;
    private array $ownedDatabases = [];
    private string $entitlementKeys;
    protected SignedSnapshot $entitlementSnapshot;
    private array $webSessions = [];

    protected function setUp(): void
    {
        parent::setUp();
        try {
            $this->prepareDatabase();
        } catch (Throwable $error) {
            $this->releaseFixtures();
            throw $error;
        }
    }

    private function prepareDatabase(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $this->host = self::liveValue('TEST_PGHOST');
        $guard->assertEnvironmentAndHost($this->host);
        $this->port = (int) self::liveValue('TEST_PGPORT');
        $this->adminUser = self::liveValue('TEST_PGUSERNAME');
        $this->adminPassword = getenv('TEST_PGPASSWORD') ?: '';
        $catalog = (new PostgresAdmin($this->host, (string) $this->port, self::liveValue('TEST_PGMAINTENANCE_DB'),
            $this->adminUser, $this->adminPassword))->catalog();
        $this->provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
        $this->database = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$guard->runId();
        $this->createDatabase($this->database, $this->migratedTemplate());
        $admin = $this->pdo($this->database, $this->adminUser, $this->adminPassword);
        self::assertSame(19, intdiv((int) $admin->query('SHOW server_version_num')->fetchColumn(), 10000));
        $passwords = [];
        foreach (ClusterRoleBootstrapper::loginRoleNames() as $role) {
            $passwords[$role] = self::liveValue('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        }
        (new ClusterRoleBootstrapper())->bootstrapClusterRoles($admin, $passwords);
        $admin->exec('GRANT org_tree_reader TO CURRENT_USER WITH ADMIN OPTION');
        $admin->exec('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_runtime');
        $route = ['host' => $this->host, 'port' => $this->port, 'database' => $this->database];
        $marker = $this->runtimePdo()->query(<<<'SQL'
            SELECT resource_ref, incarnation, recovery_generation, account_id,
                   current_user AS active_role, session_user AS login, pg_catalog.current_database() AS database
              FROM public.tenant_binding
             WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres'
               AND plane_kind='tenant_data' AND resource_ref='account:' || account_id::text
            SQL)->fetch(PDO::FETCH_OBJ);
        self::assertIsObject($marker);
        self::assertSame($this->database, $marker->database);
        self::assertSame('crm_core_runtime', $marker->login);
        self::assertSame($marker->login, $marker->active_role);
        self::assertSame(self::ACCOUNT, $marker->account_id);
        self::assertSame(self::RESOURCE, $marker->resource_ref);
        self::assertSame(self::INCARNATION, $marker->incarnation);
        self::assertSame(self::GENERATION, $marker->recovery_generation);
        self::assertSame(self::liveValue('FLEXCRM_DB_ACCOUNT_BINDING_REF'), $marker->resource_ref);
        self::assertSame(self::liveValue('FLEXCRM_DB_ACCOUNT_INCARNATION'), $marker->incarnation);
        self::assertSame(self::liveValue('FLEXCRM_DB_ACCOUNT_RECOVERY_GENERATION'), $marker->recovery_generation);
        $this->bindingMarker = $marker;
        $this->accountId = $marker->account_id;
        $route += ['resource_ref' => $marker->resource_ref, 'incarnation' => $marker->incarnation,
            'recovery_generation' => $marker->recovery_generation];
        $this->app = $this->bootRuntime(
            static fn (array $route): PDO => new PostgresConnector()->connect($route),
            routeOverrides: $route,
            password: $passwords['crm_core_runtime'],
        );
        $base = [
            'driver' => 'pgsql', 'host' => $this->host, 'port' => $this->port, 'database' => $this->database,
            'username' => $this->adminUser, 'password' => $this->adminPassword, 'url' => null, 'sslmode' => 'prefer',
        ];
        $this->app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('p', 32)),
            'database.connections.task_fixture_admin' => $base,
            'database.connections.tenant_bootstrap_admin' => $base,
        ]);
        if (!$this->app->getProvider(OrgStructureServiceProvider::class)) {
            $this->app->register(OrgStructureServiceProvider::class);
        }
        $this->admin = $this->app['db']->connection('task_fixture_admin');
        $this->prepareEntitlementSnapshot();
        $this->seed();
    }

    protected function tearDown(): void
    {
        try {
            $this->releaseFixtures();
        } finally {
            parent::tearDown();
        }
    }

    private function releaseFixtures(): void
    {
        try {
            if (isset($this->app)) {
                foreach (array_keys($this->app['db']->getConnections()) as $connection) {
                    $this->app['db']->purge($connection);
                }
            }
            foreach (array_reverse($this->ownedDatabases) as $database) {
                $this->provisioner->drop($database, $database);
            }
        } finally {
            if (isset($this->entitlementKeys)) {
                unlink($this->entitlementKeys.'/keys.json');
                rmdir($this->entitlementKeys);
            }
        }
    }

    protected function departmentQuota(): string
    {
        return '3';
    }

    protected function seatQuota(): string
    {
        return '10';
    }

    protected function entitlementPolicy(): SnapshotPolicy
    {
        return new SnapshotPolicy('active', 'none', 'holding', null,
            ['base:plan' => ['state' => 'active', 'plan_version' => 'enterprise@1']],
            ['org.holding_mode' => true], ['org.departments.max' => $this->departmentQuota(), 'org.seats.max' => $this->seatQuota()]);
    }

    private function prepareEntitlementSnapshot(): void
    {
        $this->entitlementKeys = sys_get_temp_dir().'/flexcrm-org-entitlements-'.bin2hex(random_bytes(8));
        mkdir($this->entitlementKeys, 0700);
        $keyId = 'org-http-fixture';
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($this->entitlementKeys.'/keys.json', json_encode(['keys' => [
            $keyId => ['status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair))],
        ]], JSON_THROW_ON_ERROR));
        $this->app['config']->set('org_structure.entitlement_public_keys', $this->entitlementKeys);
        $this->entitlementSnapshot = (new Ed25519SnapshotSigner(new JcsCanonicalizer()))
            ->sign($this->accountId, 1, new DateTimeImmutable(), $this->entitlementPolicy(), $keyId, sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);
    }

    protected function migratedTemplate(): string
    {
        return 'flexcrm_test_'.TestGuardConfig::forPrefix('flexcrm')->runId().'_tpl_v1';
    }

    protected function selection(?ExtensionRef $scope = null, ?BindingExpectation $binding = null): Selection
    {
        return parent::selection($scope, $binding ?? new BindingExpectation($this->bindingMarker->resource_ref, $this->bindingMarker->incarnation, '1'));
    }

    private function createDatabase(string $database, string $template = 'template0'): void
    {
        $this->provisioner->create($database, $template);
        $this->ownedDatabases[] = $database;
    }

    /** @param class-string<PDO> $pdoClass */
    protected function controlDatabase(string $pdoClass = PDO::class): Connection
    {
        $database = 'flexcrm_test_'.TestGuardConfig::forPrefix('flexcrm')->runId().'_cp';
        $this->createDatabase($database);
        $this->app['config']->set('database.connections.central', [
            'driver' => 'pgsql', 'host' => $this->host, 'port' => $this->port, 'database' => $database,
            'username' => $this->adminUser, 'password' => $this->adminPassword, 'url' => null, 'sslmode' => 'prefer',
        ]);

        return $this->app['db']->connection('central')
            ->setPdo($this->pdo($database, $this->adminUser, $this->adminPassword, $pdoClass));
    }

    protected function runtimePdo(): PDO
    {
        return $this->pdo($this->database, 'crm_core_runtime', self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'));
    }

    /** @param class-string<PDO> $pdoClass */
    protected function pdo(string $db, string $login, string $password, string $pdoClass = PDO::class): PDO
    {
        $pdo = new $pdoClass("pgsql:host={$this->host};port={$this->port};dbname={$db};connect_timeout=5", $login, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false, Pgsql::ATTR_DISABLE_PREPARES => true,
        ]);
        PostgresIdentity::verify($pdo, $db, $login, restricted: $login !== $this->adminUser);

        return $pdo;
    }

    protected function seed(): void
    {
        $this->member = UuidV7::generate();
        $this->foreignUser = UuidV7::generate();
        $this->foreignCompany = UuidV7::generate();
        $this->departments = [UuidV7::generate(), UuidV7::generate()];
        sort($this->departments);
        $this->admin->transaction(function (): void {
            $db = $this->admin;
            $root = OrgIdentifier::companyLabel(self::COMPANY);
            $foreign = OrgIdentifier::companyLabel($this->foreignCompany);
            $db->table('org.org_companies')->insert([
                ['id' => self::COMPANY, 'name' => 'Mercury Holding', 'kind' => 'holding_root', 'is_holding_root' => true,
                    'label' => $root, 'path' => $root, 'parent_company_id' => null],
                ['id' => $this->foreignCompany, 'name' => 'Mercury Foreign Company', 'kind' => 'legal_entity', 'is_holding_root' => false,
                    'label' => $foreign, 'path' => $root.'.'.$foreign, 'parent_company_id' => self::COMPANY],
            ]);
            foreach ([[self::ACTOR, self::COMPANY, 'Mercury Owner'], [$this->member, self::COMPANY, 'Mercury Member'],
                [$this->foreignUser, $this->foreignCompany, 'Mercury Foreign User']] as [$user, $company, $name]) {
                $db->table('org.org_users')->insert(['id' => $user, 'full_name' => $name, 'is_company_owner' => $user === self::ACTOR,
                    'email' => 'payrollsecret-'.$user.'@example.test', 'locale' => 'kk', 'revocation_epoch' => 1]);
                $db->table('org.org_company_members')->insert(['company_id' => $company, 'user_id' => $user]);
            }
            foreach ([$this->departments[0] => self::COMPANY, $this->departments[1] => self::COMPANY,
                UuidV7::generate() => $this->foreignCompany] as $department => $company) {
                $label = OrgIdentifier::departmentLabel($department);
                $db->table('org.org_departments')->insert(['id' => $department, 'company_id' => $company, 'label' => $label,
                    'path' => $label, 'name' => $company === self::COMPANY ? 'Mercury Operations' : 'Mercury Foreign Department']);
            }
            $snapshot = $this->entitlementSnapshot->provisioningFields();
            $claims = $this->entitlementSnapshot->claims();
            $db->table('org.org_entitlement_cache')->insert(['id' => 1, 'account_id' => $this->accountId, 'policy_epoch' => 1,
                'base_plan_version' => $claims->slots->{'base:plan'}->plan_version, 'org_mode' => $claims->org_mode,
                'payload_json' => $snapshot['payload'], 'payload_jcs' => $snapshot['payload'],
                'key_id' => $snapshot['key_id'], 'ed25519_sig' => $snapshot['signature'], 'issued_at' => $snapshot['issued_at'],
                'expires_at' => $snapshot['expires_at'], 'stale_until' => $snapshot['stale_until']]);
            $displayFields = ['default_mode' => 'hidden', 'fields' => array_fill_keys(
                ['id', 'display_name', 'name', 'full_name'], ['mode' => 'read_only'],
            )];
            $this->insertAccessRole(self::ROLE, 'auditor', array_fill_keys(
                ['org.company.view', 'org.department.view', 'org.member.view'], ['fields' => $displayFields],
            ));
            foreach ([self::ACTOR, $this->member] as $actor) {
                $this->webSessions[$actor] = $this->insertWebSession(self::ROLE, $actor);
            }
        });
    }

    protected function bindFixtureScope(Connection $db): void
    {
        $db->selectOne("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
            set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.actor_id', ?, true), set_config('flexcrm.active_role_id', ?, true)",
            [$this->accountId, $this->activeCompany, '{'.$this->activeCompany.'}', self::ACTOR, self::ROLE], false);
    }

    protected function insertAccessRole(string $id, string $slug, array $permissions): void
    {
        $account = ['account_id' => $this->accountId];
        $this->admin->table('access.acc_roles')->insert($account + [
            'id' => $id, 'company_id' => $this->activeCompany, 'code' => $slug, 'name' => $slug, 'scope_ceiling' => 'holding_all',
        ]);
        foreach ($permissions as $permission => $definition) {
            [$module, $entity, $action] = explode('.', $permission);
            $this->admin->table('access.acc_role_permissions')->insert($account + [
                'role_id' => $id, 'module_key' => $module, 'entity_key' => $entity, 'action' => $action,
                'permission_key' => $permission, 'data_scope' => $definition['scope'] ?? 'company',
                'effect' => $definition['effect'] ?? 'allow',
                'field_policy_json' => json_encode($definition['fields'] ?? ['default_mode' => 'read_write'], JSON_THROW_ON_ERROR),
                'condition_json' => isset($definition['condition']) ? json_encode($definition['condition'], JSON_THROW_ON_ERROR) : null,
            ]);
        }
    }

    protected function insertWebSession(string $role, string $actor): array
    {
        $assignment = UuidV7::generate();
        $session = UuidV7::generate();
        $key = hash('sha256', $session);
        $revision = (int) $this->admin->table('access.acc_roles')->where('id', $role)->value('role_revision');
        $this->admin->table('access.acc_user_role_assignments')->insert([
            'id' => $assignment, 'principal_type' => 'user', 'principal_id' => $actor, 'role_id' => $role, 'company_id' => $this->activeCompany,
        ]);
        $this->admin->table('access.acc_role_assignments')->insert([
            'account_id' => $this->accountId, 'id' => $assignment, 'user_id' => $actor, 'role_id' => $role,
            'scope_kind' => 'company', 'scope_company_id' => $this->activeCompany,
        ]);
        $accountSession = ['account_id' => $this->accountId, 'session_id' => $session, 'active_assignment_id' => $assignment];
        $this->admin->table('access.acc_active_role_sessions')->insert($accountSession + [
            'id' => $session, 'session_key' => $key, 'channel' => 'web_session', 'principal_type' => 'user',
            'principal_id' => $actor, 'company_id' => $this->activeCompany, 'active_role_id' => $role,
            'assignment_id' => $assignment, 'bound_role_revision' => $revision, 'session_epoch' => 1,
        ]);

        $accessEpoch = (int) $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')
            ->where('principal_id', $actor)->where('company_id', $this->activeCompany)->value('access_epoch');

        return ['key' => $key, 'session' => $session, 'assignment' => $assignment, 'revision' => $revision, 'access_epoch' => $accessEpoch];
    }

    protected function epoch(): int
    {
        return (int) $this->admin->table('org.org_tree_meta')->value('hierarchy_epoch');
    }

    protected function tenantSelection(string $actor, string $company, string $mode = 'scoped'): Selection
    {
        return $this->selection($this->scopeRef([
            'actorId' => $actor, 'companyId' => $company, 'companyMode' => $mode, 'orgEpoch' => (string) $this->epoch(),
        ]));
    }

    protected function tenant(callable $callback, string $actor = self::ACTOR, string $company = self::COMPANY): mixed
    {
        return $this->app->make(TenantRuntime::class)->run($this->tenantSelection($actor, $company), new Purpose('tenant:http'), $callback(...));
    }

    protected function request(string $method, string $path, array $input = [], array $headers = [],
        string $actor = self::ACTOR, string $mode = 'scoped', string $principal = 'spa', ?string $principalId = null,
    ): Response {
        $request = Request::create($path, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $input, JSON_THROW_ON_ERROR));
        $request->headers->add($headers);
        $session = $principal === 'spa' ? $this->webSessions[$actor] ?? null : null;
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            $this->accountId, self::COMPANY, $actor, self::ROLE, $principal, $principalId ?? $actor, $session['access_epoch'] ?? 1, 1, $this->epoch(),
            ['org.company.view', 'org.company.create', 'org.company.edit', 'org.department.view', 'org.department.create',
                'org.department.edit', 'org.member.view', 'org.member.edit', 'org.settings.view', 'org.settings.edit',
                'wsp.member.remove', 'org.member.invite', 'holding_tree'],
            ['org.company.view'], sessionEpoch: $session === null ? 0 : 1,
            roleRevision: $session['revision'] ?? 0, sessionKey: $session['key'] ?? null, assignableRoleIds: [self::ROLE],
        ));

        return $this->dispatch($request, $this->tenantSelection($actor, self::COMPANY, $mode));
    }

    protected function dispatch(Request $request, Selection $selection): Response
    {
        $request->attributes->set(Selection::class, $selection);
        $kernel = $this->app->make(Kernel::class);
        $kernel->setGlobalMiddleware(array_values(array_diff($kernel->getGlobalMiddleware(), [ContextRequestBoundaryMiddleware::class])));

        return $this->app->make(ContextRequestBoundary::class)->handle($request, $kernel);
    }

    protected function controlPlane(callable $reply): WireProtocol
    {
        $fixture = new WireFixture();
        $protocol = static fn (string $cell): WireProtocol => new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm', $cell, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central',
                signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
            ),
            $fixture,
            nonceStore: new InMemoryRingNonceStore(),
        );
        $tenant = $protocol('crm');
        $authority = $protocol('central');
        $db = $this->app['db'];
        $transport = new class($authority, $db, $reply(...), $this->entitlementSnapshot, $this->accountId) implements WireTransportInterface {
            public function __construct(private WireProtocol $authority, private \Illuminate\Database\DatabaseManager $db,
                private \Closure $reply, private SignedSnapshot $snapshot, private string $accountId) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                foreach ($this->db->getConnections() as $connection) {
                    \PHPUnit\Framework\Assert::assertSame(0, $connection->transactionLevel(), 'Wire transport entered with an open transaction');
                }
                if ($request->method === 'GET' && $request->path === '/internal/v1/entitlements/'.$this->accountId.'/snapshot') {
                    $call = $this->authority->verifyRequest($request,
                        new WireOperation('cp.entitlements.get_signed_snapshot', 'GET', $request->path, false, accountLevel: true));
                    $data = json_decode($this->snapshot->envelope(new JcsCanonicalizer()), false, flags: JSON_THROW_ON_ERROR);

                    return $this->authority->response($call, WireResult::applied($data, revision: $data->policy_epoch));
                }
                $operation = match ($request->method.' '.$request->path) {
                    'POST /internal/v1/identity/issue-invitation' => 'cp.identity.issue_invitation',
                    'POST /internal/v1/identity/revoke-membership' => 'cp.identity.revoke_membership',
                    'POST /internal/v1/identity/list-tokens' => 'cp.identity.list_tokens',
                    'POST /internal/v1/identity/issue-token' => 'cp.identity.issue_token',
                    'POST /internal/v1/identity/revoke-token' => 'cp.identity.revoke_token',
                    'POST /internal/v1/quotas/acquire-capacity' => 'cp.quotas.acquire_capacity',
                    'POST /internal/v1/quotas/acquire-seat' => 'cp.quotas.acquire_seat',
                    'POST /internal/v1/quotas/release-capacity' => 'cp.quotas.release_capacity',
                    'POST /internal/v1/quotas/release-seat' => 'cp.quotas.release_seat',
                    default => throw new \InvalidArgumentException('Unknown control plane wire route.'),
                };
                $call = $this->authority->verifyRequest($request,
                    new WireOperation($operation, 'POST', $request->path, $operation !== 'cp.identity.list_tokens', accountLevel: true));
                $result = ($this->reply)(basename($request->path), $call);
                if ($result instanceof WireResponse) {
                    return $result;
                }

                return $this->authority->response($call, WireResult::applied((object) $result));
            }
        };
        $wire = new WireClient($tenant, $transport, $db->getConnections(...));
        $this->app->instance(WireProtocol::class, $tenant);
        $this->app->instance(WireClient::class, $wire);
        $this->app->instance(ControlPlaneIdentityWireClient::class, new ControlPlaneIdentityWireClient($wire, $tenant->headers));

        return $authority;
    }

    protected static function json(Response $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}

#[Group('pg-integration')]
final class OrgRestApiTest extends OrgHttpPostgresTestCase
{
    public function test_org_routes_write_read_and_remove_memberships_with_documented_responses(): void
    {
        $allocation = UuidV7::generate();
        $this->controlPlane(static fn (string $operation, \FlexChassis\Wire\Server\WireCall $call): array => match ($operation) {
            'acquire-capacity' => ['allocation_ref' => $allocation, 'resource_id' => $call->payload()->resource_id],
        });
        $companies = '/api/v1/org/companies';
        $company = $this->request('POST', $companies, ['name' => 'Mercury Branch', 'kind' => 'legal_entity'],
            ['Idempotency-Key' => 'create-company'], mode: 'holding_all');
        $id = self::json($company, 201)['id'];
        self::assertSame($allocation, $this->admin->table('org.org_companies')->where('id', $id)->value('capacity_allocation_ref'));
        $this->assertConforms($company, 'post', $companies, 201);
        $show = $this->request('GET', $companies.'/'.$id, mode: 'holding_all');
        self::assertSame('Mercury Branch', self::json($show, 200)['name']);
        $this->assertConforms($show, 'get', $companies.'/{id}');
        $this->assertConforms($this->request('GET', $companies), 'get', $companies);
        $this->assertConforms($this->request('GET', $companies.'/'.$this->foreignCompany), 'get', $companies.'/{id}', 404);

        $path = '/api/v1/org/departments';
        $create = $this->request('POST', $path, ['name' => 'Engineering'], ['Idempotency-Key' => 'create-department']);
        $department = self::json($create, 201)['id'];
        $this->assertConforms($create, 'post', $path, 201);
        $url = $path.'/'.$department;
        $update = $this->request('PATCH', $url, ['name' => 'Product Engineering'],
            ['Idempotency-Key' => 'edit-department', 'If-Match' => $create->headers->get('ETag')]);
        self::assertSame('Product Engineering', self::json($update, 200)['name']);
        $this->assertConforms($update, 'patch', $path.'/{id}');
        $member = ['user_id' => $this->member];
        $this->assertConforms($this->request('POST', $url.'/members', $member, ['Idempotency-Key' => 'add-member']),
            'post', $path.'/{id}/members', 201);
        $this->assertConforms($this->request('DELETE', $url.'/members', $member, ['Idempotency-Key' => 'remove-member']),
            'delete', $path.'/{id}/members', 204);
        self::assertFalse($this->admin->table('org.org_department_members')->where('department_id', $department)->exists());
        self::assertSame(404, $this->request('GET', '/register')->getStatusCode());
    }

    private function assertConforms(Response $response, string $method, string $path, int $status = 200): void
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $contract = Yaml::parseFile(dirname(__DIR__, 5).'/contracts/api/v1/paths/org.yaml');
        $definition = $contract['paths'][$path][$method]['responses'][$status];
        if (($definition['$ref'] ?? null) === '#/components/responses/Problem') {
            $definition = $contract['components']['responses']['Problem'];
        }
        if ($status === 204) {
            self::assertSame('', $response->getContent());
            self::assertArrayNotHasKey('content', $definition);

            return;
        }
        $type = $response->headers->get('Content-Type');
        self::assertArrayHasKey($type, $definition['content']);
        $schema = (object) ($definition['content'][$type]['schema'] + ['components' => $contract['components']]);
        $result = (new Validator())->validate(json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR),
            json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR));
        self::assertTrue($result->isValid(), $result->isValid() ? '' : json_encode((new ErrorFormatter())->format($result->error())));
    }
}
