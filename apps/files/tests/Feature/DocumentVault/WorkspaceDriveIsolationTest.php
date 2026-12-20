<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\Routing;
use InvalidArgumentException;
use Packman\Context\Exceptions\ScopeUnavailableException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Throwable;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Tenancy\RestoreTenantContext;

/** The CRM kernel issues the proof over TLS. Fixtures only write to its guarded per-test clone. */
abstract class WorkspaceDriveCase extends TestCase
{
    protected Application $app;
    protected Connection $admin;
    protected string $actor;
    protected string $parent;
    protected string $company;
    protected string $role;
    protected string $secondRole;
    protected string $department;
    protected array $fixture;
    private array $pipes;
    private ?Closure $inspect = null;
    private ?Throwable $inspectionFailure = null;

    protected function withWorkspace(Closure $test, bool $uploadAuthorities = false): void
    {
        $previous = Container::getInstance();
        $origin = getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        $root = dirname(__DIR__, 5);
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', <<<'PHP'
            require 'tools/vendor/autoload.php';
            (new PHPUnit\TextUI\Configuration\Builder())->build(['phpunit', '--no-configuration']);
            require 'apps/crm/vendor/autoload.php';
            require 'apps/crm/tests/Feature/Tenancy/FilesDriveAdmissionTest.php';
            FlexCrm\Tests\CrmCore\Feature\Tenancy\FilesDriveAdmissionTest::serve();
            PHP], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, $root, array_replace(getenv(), [
                'DB_USERNAME' => 'crm_core_runtime', 'DB_PASSWORD' => getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'),
                'TEST_SERVICE_PATH' => $root.'/apps/crm', 'TEST_FRAMEWORK_AUTOLOAD' => $root.'/apps/crm/vendor/autoload.php',
                'APP_PACKAGES_CACHE' => getenv('APP_PACKAGES_CACHE').'.crm',
                'APP_SERVICES_CACHE' => getenv('APP_SERVICES_CACHE').'.crm',
                'FLEXCRM_TEST_FILES_UPLOAD_AUTHORITIES' => $uploadAuthorities ? '1' : '0',
            ]));
        $this->pipes = $pipes;
        try {
            $this->fixture = json_decode(fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            $database = $this->fixture['database'];
            $guard = TestGuardConfig::forPrefix('flexcrm');
            $host = getenv('TEST_PGHOST');
            self::assertIsString($host);
            $guard->assertEnvironmentAndHost($host);
            $port = filter_var(getenv('TEST_PGPORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            self::assertIsInt($port);
            $catalog = (new PostgresAdmin($host, (string) $port, getenv('TEST_PGMAINTENANCE_DB'),
                getenv('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: ''))->catalog();
            $owned = (new TestResourceGuard($guard, $catalog))->assertOwnedDestructiveTarget($database);
            self::assertSame('account', $owned['kind']);
            putenv('FLEXCRM_CRM_WIRE_ORIGIN='.$this->fixture['origin']);
            putenv('FLEXCRM_CRM_WIRE_CA='.$this->fixture['mount'].'/ca.pem');
            $this->app = require $root.'/apps/files/bootstrap/app.php';
            $this->app->make(Kernel::class)->bootstrap();
            $this->app['config']->set([
                'runtime.tenant_binding' => $this->fixture['binding'], 'files.wire_key_directory' => $this->fixture['mount'],
                'database.connections.pgsql.url' => null,
                'database.connections.pgsql.host' => $host,
                'database.connections.pgsql.port' => $port,
                'database.connections.pgsql.database' => $database,
                'database.connections.workspace_fixture' => [
                    'driver' => 'pgsql', 'host' => $host, 'port' => $port, 'database' => $database,
                    'username' => getenv('TEST_PGUSERNAME'), 'password' => getenv('TEST_PGPASSWORD') ?: '',
                ],
            ]);
            $this->app['db']->purge('pgsql');
            $identity = $this->app['db']->connection('pgsql')->getPdo()->query(<<<'SQL'
                SELECT current_database() AS database_name, session_user AS runtime_role, oid
                FROM pg_catalog.pg_database WHERE datname = current_database()
                SQL)->fetch(\PDO::FETCH_ASSOC);
            self::assertSame($database, $identity['database_name'] ?? null);
            self::assertSame('office_files_runtime', $identity['runtime_role'] ?? null);
            self::assertSame($owned['oid'], (int) ($identity['oid'] ?? 0));
            $this->admin = $this->app['db']->connection('workspace_fixture');
            self::assertSame($database, $this->admin->scalar('SELECT current_database()'));
            $this->app['events']->listen(Routing::class, function (Routing $event): void {
                if ($this->inspect !== null) {
                    $inspect = $this->inspect;
                    $this->inspect = null;
                    try {
                        $inspect($event->request->user());
                    } catch (Throwable $failure) {
                        $this->inspectionFailure = $failure;
                        throw $failure;
                    }
                }
            });
            $this->seedWorkspace();
            $test();
        } finally {
            if (isset($this->app)) {
                foreach (array_keys($this->app['db']->getConnections()) as $name) {
                    $this->app['db']->purge($name);
                }
            }
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            putenv($origin === false ? 'FLEXCRM_CRM_WIRE_ORIGIN' : 'FLEXCRM_CRM_WIRE_ORIGIN='.$origin);
            putenv($ca === false ? 'FLEXCRM_CRM_WIRE_CA' : 'FLEXCRM_CRM_WIRE_CA='.$ca);
            HandleExceptions::flushState($this);
            Container::setInstance($previous);
        }
        self::assertSame(0, $exit);
    }

    private function seedWorkspace(): void
    {
        $this->parent = $this->fixture['company'];
        $this->company = $this->admin->table('org.companies')->where('parent_company_id', $this->parent)->value('id');
        $this->actor = json_decode(sodium_base642bin(explode('.', $this->fixture['assertion'])[1],
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), true, flags: JSON_THROW_ON_ERROR)['sub'];
        $this->admin->table('org.company_members')->insert(['company_id' => $this->company, 'user_id' => $this->actor]);
        $this->role = UuidV7::generate();
        $this->secondRole = UuidV7::generate();
        $this->department = UuidV7::generate();
        $account = $this->fixture['binding']['account_id'];
        foreach ([$this->role => 'company_admin', $this->secondRole => 'employee'] as $role => $slug) {
            $this->admin->table('access.roles')->insert([
                'account_id' => $account, 'company_id' => $this->company, 'id' => $role, 'name' => $slug,
                'code' => $slug, 'scope_ceiling' => 'company',
            ]);
            $this->admin->table('access.role_permissions')->insert([
                'account_id' => $account, 'role_id' => $role, 'module_key' => 'files', 'entity_key' => 'objects',
                'action' => 'read', 'permission_key' => 'files.objects.read', 'data_scope' => 'company', 'effect' => 'allow',
                'field_policy_json' => json_encode(['default_mode' => 'read_only', 'fields' => []], JSON_THROW_ON_ERROR),
            ]);
            $this->admin->table('access.user_role_assignments')->insert([
                'company_id' => $this->company, 'principal_id' => $this->actor, 'principal_type' => 'user',
                'role_id' => $role, 'is_default' => $role === $this->role,
            ]);
            $this->admin->table('files.ref_acc_roles')->insert([
                'company_id' => $this->company, 'id' => $role, 'slug' => $slug, 'synced_at' => now(),
            ]);
        }
        foreach ([$this->company, $this->parent] as $company) {
            $this->admin->table('files.ref_org_companies')->insert(['company_id' => $company, 'id' => $company, 'synced_at' => now()]);
            $this->admin->table('files.ref_org_users')->insert(['company_id' => $company, 'id' => $this->actor, 'synced_at' => now()]);
        }
        $this->admin->table('files.ref_acc_roles')->insert([
            'company_id' => $this->parent, 'id' => $this->fixture['role'], 'slug' => 'auditor', 'synced_at' => now(),
        ]);
        $this->admin->table('files.ref_org_departments')->insert([
            'company_id' => $this->company, 'id' => $this->department, 'path' => 'org', 'synced_at' => now(),
        ]);
        $this->admin->table('files.ref_org_members')->insert([
            'company_id' => $this->company, 'user_id' => $this->actor, 'department_id' => $this->department,
            'member_role' => 'member', 'is_primary' => true, 'synced_at' => now(),
        ]);
    }

    protected function drive(string $name, string $profile, string $ownerType, string $ownerId, ?string $company = null): array
    {
        $tenant = ['tenant_id' => $company ?? $this->company];
        $id = UuidV7::generate();
        $root = UuidV7::generate();
        $this->admin->table('files.v_drives')->insert($tenant + [
            'id' => $id, 'owner_id' => $ownerId, 'owner_type' => $ownerType, 'profile' => $profile,
            'name' => $name, 'root_node_id' => $root,
        ]);
        $this->admin->table('files.v_nodes')->insert($tenant + [
            'id' => $root, 'drive_id' => $id, 'profile' => $profile, 'kind' => 'folder', 'name' => $name, 'name_key' => $name,
        ]);
        $this->admin->table('files.v_node_grants')->insert($tenant + [
            'id' => UuidV7::generate(), 'node_id' => $root, 'subject_type' => 'org_user', 'subject_id' => $this->actor,
            'role_key' => 'reader', 'role_version' => 1, 'scope' => 'subtree',
        ]);

        return [$id, $root];
    }

    protected function switchRole(string $role): void
    {
        $assignment = $this->admin->table('access.user_role_assignments')->where('principal_id', $this->actor)
            ->where('company_id', $this->company)->where('role_id', $role)->whereNull('revoked_at')->value('id');
        self::assertNotNull($assignment);
        self::assertSame(1, $this->admin->table('access.active_role_sessions')->where('company_id', $this->company)
            ->where('principal_id', $this->actor)->update([
                'active_role_id' => $role, 'assignment_id' => $assignment, 'session_epoch' => $this->admin->raw('session_epoch + 1'),
                'bound_role_revision' => $this->admin->table('access.roles')->where('id', $role)->value('role_revision'),
            ]));
    }

    protected function getPage(string $query = 'per_page=1', ?string $role = null, ?string $company = null,
        ?Closure $inspect = null, ?string $assertion = null, string $mode = 'admit'): Response
    {
        return $this->surface('/api/v1/drives?'.$query, 'GET', role: $role, company: $company,
            inspect: $inspect, assertion: $assertion, mode: $mode);
    }

    /** Permit one real owner admission request on the isolated CRM TLS socket. */
    protected function expectAdmission(string $mode = 'admit'): void
    {
        self::assertNotFalse(fwrite($this->pipes[0], $mode."\n"));
    }

    protected function surface(string $path, string $method = 'GET', ?array $payload = null, ?string $key = null,
        ?string $role = null, ?string $company = null, ?Closure $inspect = null, ?string $assertion = null,
        string $mode = 'admit', ?string $etag = null, array $extraHeaders = []): Response
    {
        $headers = [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.($assertion ?? $this->fixture['assertion']),
            'HTTP_FLEXCRM_COMPANY_ID' => $company ?? $this->company, 'HTTP_FLEXCRM_ACTIVE_ROLE' => $role ?? $this->role,
            'CONTENT_TYPE' => 'application/json',
        ] + $extraHeaders;
        if ($key !== null) {
            $headers['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        if ($etag !== null) {
            $headers['HTTP_IF_MATCH'] = $etag;
        }
        $request = Request::create($path, $method, server: $headers,
            content: $payload === null ? '' : json_encode((object) $payload, JSON_THROW_ON_ERROR));
        $this->inspect = $inspect;
        $this->expectAdmission($mode);
        $response = $this->app->make(Kernel::class)->handle($request);
        if ($this->inspectionFailure !== null) {
            throw $this->inspectionFailure;
        }
        self::assertNull($this->inspect);
        self::assertFalse($request->attributes->has(ScopeContext::class));
        self::assertFalse($request->attributes->has(FilesDrivePrincipal::class));
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);
        self::assertSame(0, $this->app['db']->connection('pgsql')->transactionLevel());
        $this->assertNoVaulterFrame();

        return $response;
    }

    protected function assertNoVaulterFrame(): void
    {
        try {
            $this->app->make(TenantResolver::class)->current();
            self::fail('Vaulter must reject a missing Files company frame.');
        } catch (ScopeUnavailableException $exception) {
            self::assertSame('Vaulter requires a binding-verified Files company frame.', $exception->getMessage());
        }
    }

    protected function page(Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode());
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if ($status === 200) {
            self::assertSame(['data', 'meta'], array_keys($body));
            self::assertSame(['next_cursor', 'per_page'], array_keys($body['meta']));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        } else {
            self::assertArrayNotHasKey('data', $body);
            self::assertArrayNotHasKey('meta', $body);
            self::assertStringNotContainsString('workspace-marker', $response->getContent());
        }

        return $body;
    }

    protected function assertion(string $subject, int $epoch): string
    {
        $keys = $this->fixture['mount'].'/verification.json';
        $ring = json_decode(file_get_contents($keys), true, flags: JSON_THROW_ON_ERROR);
        $pair = sodium_crypto_sign_keypair();
        $ring['keys']['workspace'] = base64_encode(sodium_crypto_sign_publickey($pair));
        file_put_contents($keys, json_encode($ring, JSON_THROW_ON_ERROR));
        $encode = static fn (string $bytes): string => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $jcs = new JcsCanonicalizer();
        $data = $encode($jcs->canonicalizeValue(['alg' => 'EdDSA', 'kid' => 'workspace', 'typ' => 'account-access+jwt'])).'.'
            .$encode($jcs->canonicalizeValue([
                'iss' => 'https://id.flex1.ru', 'aud' => $this->fixture['binding']['account_id'], 'sub' => $subject,
                'jti' => UuidV7::generate(), 'iat' => time(), 'exp' => time() + 45, 'rev_epoch' => 1,
                'acc_rev_epoch' => 1, 'pol_epoch' => $epoch,
            ]));
        $signature = sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);

        return $data.'.'.$encode($signature);
    }
}

final class WorkspaceDriveIsolationTest extends WorkspaceDriveCase
{
    public function testRealCompanyGrantOwnerAndAclBeforeProjection(): void
    {
        $this->withWorkspace(function (): void {
            [$own, $root] = $this->drive('workspace-marker-child', 'company', 'org_company', $this->company);
            [$parent] = $this->drive('workspace-marker-parent', 'company', 'org_company', $this->parent, $this->parent);
            $this->drive('workspace-marker-project', 'crm-entity', 'crm_deal', UuidV7::generate());
            $this->drive('workspace-marker-stale', 'department', 'org_department', UuidV7::generate());
            $this->drive('workspace-marker-other-user', 'personal', 'org_user', UuidV7::generate());
            $actor = null;
            $result = $this->page($this->getPage(inspect: function (FilesDrivePrincipal $current) use (&$actor): void {
                $actor = $current;
                $this->app->make(OfficeFilesTransactionContext::class)->run($this->app['db']->connection('pgsql'), $current->scope,
                    function (Connection $db) use ($current): void {
                        $current->assertCurrent($db);
                        self::assertSame('office_files_runtime', $db->scalar('SELECT session_user', [], false));
                        self::assertSame($this->company, $db->scalar("SELECT current_setting('vaulter.tenant_id')", [], false));
                        self::assertNotSame($current->scope->accountId, $this->company);
                        $directory = $this->app->make(SubjectDirectory::class);
                        self::assertSame([$this->department], $directory->departments($this->company, $this->actor, $this->role));
                        self::assertNull($directory->departments($this->company, $this->actor, $this->secondRole));
                    });
            }));
            self::assertFalse($actor->can(FilesDrivePrincipal::READ));
            self::assertSame([['id' => $own, 'name' => 'workspace-marker-child', 'profile' => 'company', 'status' => 'active']], $result['data']);
            self::assertNull($result['meta']['next_cursor']);
            $this->page($this->getPage(role: $this->fixture['role']), 403);
            $foreign = $this->page($this->getPage(role: $this->fixture['role'], company: $this->parent));
            self::assertSame([$parent], array_column($foreign['data'], 'id'));
            self::assertNull($foreign['meta']['next_cursor']);
            $this->page($this->getPage(assertion: $this->assertion($this->actor, 2)), 403);
            foreach (["/api/v1/drives/$own", "/api/vaulter/v1/drives/$own", "/api/v1/files/$root/stream",
                "/api/v1/files/nodes/$root/preview", "/api/v1/files/nodes/$root/versions", "/api/v1/files/shares/$root"] as $path) {
                $request = Request::create($path, 'GET', server: [
                    'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->fixture['assertion'],
                    'HTTP_FLEXCRM_COMPANY_ID' => $this->company, 'HTTP_FLEXCRM_ACTIVE_ROLE' => $this->role,
                ]);
                $response = $this->app->make(Kernel::class)->handle($request);
                self::assertSame(403, $response->getStatusCode());
                self::assertStringNotContainsString('workspace-marker', $response->getContent());
            }
            $this->admin->table('files.v_node_grants')->where('node_id', $root)->delete();
            self::assertSame([], $this->page($this->getPage())['data']);
            $this->admin->table('files.v_node_grants')->insert([
                'id' => UuidV7::generate(), 'tenant_id' => $this->company, 'node_id' => $root, 'subject_type' => 'acc_role',
                'subject_id' => $this->role, 'role_key' => 'reader', 'role_version' => 1, 'scope' => 'subtree',
            ]);
            self::assertSame([$own], array_column($this->page($this->getPage())['data'], 'id'));
            [$personal] = $this->drive('workspace-marker-own-personal', 'personal', 'org_user', $this->actor);
            self::assertEqualsCanonicalizing([$own, $personal], array_column($this->page($this->getPage('per_page=20'))['data'], 'id'));
            $this->admin->table('files.ref_org_users')->where('company_id', $this->company)->update(['is_active' => false]);
            self::assertSame([], $this->page($this->getPage())['data']);
        });
    }

    public function testHostTenantRejectsAnotherCompanyAndRestoresWorkerAfterFailure(): void
    {
        $this->withWorkspace(function (): void {
            $resolver = $this->app->make(TenantResolver::class);
            self::assertInstanceOf(HostTenantResolver::class, $resolver);
            self::assertInstanceOf(ResolvesOwnerTenant::class, $resolver);
            $this->assertNoVaulterFrame();

            $scopes = [];
            $owners = [];
            $readScope = function (FilesDrivePrincipal $current) use ($resolver, &$scopes, &$owners): void {
                $company = $current->scope->scopeId;
                $scopes[$company] = $current->scope;
                $this->app->make(OfficeFilesTransactionContext::class)->run($this->app['db']->connection('pgsql'), $current->scope,
                    function (Connection $db) use ($company, $current, $resolver, &$owners): void {
                        $owners[$company] = OrgCompanyReference::query()->findOrFail($company);
                        self::assertSame($this->actor, $current->scope->actorId);
                        self::assertSame($company, $db->scalar("SELECT current_setting('vaulter.tenant_id')", [], false));
                        self::assertSame($current->scope->activeRoleId, $db->scalar("SELECT current_setting('flexcrm.active_role_id')", [], false));
                        self::assertNotSame($current->scope->accountId, $company);
                        self::assertSame($company, $resolver->current());
                        self::assertSame($company, $resolver->tenantOf($owners[$company]));
                    });
            };
            $this->page($this->getPage(inspect: $readScope));
            $this->page($this->getPage(role: $this->fixture['role'], company: $this->parent, inspect: $readScope));
            $this->switchRole($this->secondRole);
            $this->page($this->getPage(role: $this->secondRole, inspect: $readScope));
            self::assertSame($this->secondRole, $scopes[$this->company]->activeRoleId);
            self::assertSame($scopes[$this->company]->accountId, $scopes[$this->parent]->accountId);

            $this->app['config']->set([
                'database.connections.pgsql.username' => 'office_files_worker',
                'database.connections.pgsql.password' => getenv('FLEXCRM_DB_PASSWORD_OFFICE_FILES_WORKER'),
            ]);
            $this->app['db']->purge('pgsql');
            $db = $this->app['db']->connection('pgsql');
            self::assertSame('office_files_worker', $db->scalar('SELECT session_user', [], false));
            $runtime = $this->app->make(OfficeFilesTransactionContext::class);
            $restore = $this->app->make(RestoreTenantContext::class);
            $this->assertNoVaulterFrame();

            $jobA = (object) ['tenantId' => $this->company];
            $jobB = (object) ['tenantId' => $this->parent];
            $failure = new RuntimeException('Deliberate interruption of job A.');
            try {
                $runtime->run($db, $scopes[$this->company], function (Connection $db) use ($resolver, $restore, $owners, $jobA, $jobB, $failure): void {
                    self::assertNull($resolver->tenantOf($owners[$jobB->tenantId]));
                    try {
                        $restore->run($jobB->tenantId, static fn () => self::fail('A foreign job entered run().'));
                        self::fail('run() must reject a job from company B in the company A frame.');
                    } catch (InvalidArgumentException $exception) {
                        self::assertSame('Work tenant_id does not match the active host scope.', $exception->getMessage());
                    }
                    try {
                        $restore->handle($jobB, static fn () => self::fail('A foreign job entered handle().'));
                        self::fail('handle() must reject a job from company B in the company A frame.');
                    } catch (InvalidArgumentException $exception) {
                        self::assertSame('Work tenant_id does not match the active host scope.', $exception->getMessage());
                    }
                    self::assertNull(RestoreTenantContext::current());
                    self::assertSame($jobA->tenantId, $resolver->current());
                    self::assertSame($jobA->tenantId, $db->scalar("SELECT current_setting('vaulter.tenant_id')", [], false));
                    $restore->handle($jobA, static function (object $job) use ($resolver, $failure): never {
                        self::assertSame($job->tenantId, RestoreTenantContext::current());
                        self::assertSame($job->tenantId, $resolver->current());
                        throw $failure;
                    });
                    self::fail('The failed job did not propagate its exception.');
                });
            } catch (RuntimeException $exception) {
                self::assertSame($failure, $exception);
            }

            self::assertNull(RestoreTenantContext::current());
            $this->assertNoVaulterFrame();
            $result = $runtime->run($db, $scopes[$this->parent], static function (Connection $db) use ($resolver, $restore, $owners, $jobB): string {
                return $restore->handle($jobB, static function (object $job) use ($db, $resolver, $owners): string {
                    self::assertSame($job->tenantId, RestoreTenantContext::current());
                    self::assertSame($job->tenantId, $db->scalar("SELECT current_setting('vaulter.tenant_id')", [], false));
                    self::assertSame($job->tenantId, $resolver->tenantOf($owners[$job->tenantId]));

                    return $resolver->current();
                });
            });
            self::assertSame($this->parent, $result);
            self::assertSame(0, $db->transactionLevel());
            self::assertNull(RestoreTenantContext::current());
            $this->assertNoVaulterFrame();
        });
    }
}
