<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Testing\{PostgresAdmin, ServiceComponentTestCase, TestGuardConfig, TestResourceGuard};
use FlexCrm\Feed\FeedPublicationScopeFacility;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedMutationAuthorityFence, FeedOwnerTransactionRunner, SocKitActor, TariffGatedActionAuthorizer};
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedPanelProvider, SocKitPanelMigration};
use Illuminate\Database\{Connection, PostgresConnection};
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\{AudienceSpec, AudienceVerdict, AuthorizationDecision};
use SocKit\Operations\Contracts\{MutationAuthorityFence, OwnerTransactionRunner};
use SocKit\Operations\Data\MutationRequest;
use SocKit\Operations\Data\{CommandEnvelope, OperationHandle};
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Posts\Posts;
use SocKit\Schema\Internal\SnapshotDdl;
use SocKit\Support\Data\{CommandKey, CommandNamespace, HostEntityRef, ResourceRef, Revision};
use SocKit\Support\Enums\ResourceKind;
use SocKit\Surfaces\Contracts\{TargetResolver, TargetWriteFence};
use SocKit\Surfaces\Data\{Incarnation, SurfaceKindId, SurfaceRef, TargetRef, TargetResolution};
use SocKit\Surfaces\Enums\TargetLifecycle;
use SocKit\Surfaces\SurfaceInstances;
use SocKit\Testing\FakeActionAuthorizer;
use Symfony\Component\Console\Output\BufferedOutput;
use Tenant\Data\Context\Purpose;

require_once __DIR__.'/../Support/FeedPostgresFixture.php';

#[Group('postgres')]
final class CompanyFeedSocKitPostgresTest extends ServiceComponentTestCase
{
    private string $keys;

    public function createApplication(): Application
    {
        $this->keys = sys_get_temp_dir().'/workspace-'.bin2hex(random_bytes(12));
        $previous = getenv('FEED_ENTITLEMENT_KEY_DIR');
        putenv('FEED_ENTITLEMENT_KEY_DIR='.$this->keys);
        try {
            return parent::createApplication();
        } finally {
            putenv($previous === false ? 'FEED_ENTITLEMENT_KEY_DIR' : 'FEED_ENTITLEMENT_KEY_DIR='.$previous);
        }
    }

    public function testSignedSurfaceReadsAndRootRollbackAcrossRuntimeAndWorker(): void
    {
        $db = $this->runtimeConnection();
        $a = FeedPostgresFixture::access($db, []);
        $b = FeedPostgresFixture::access($db, [], account: $a->accountId());
        $tx = $this->app->make(FeedTransaction::class);
        $fixture = $this->fixture($db);
        $surfaces = [];
        $versions = [];
        foreach ([$a, $b] as $access) {
            $versions[$access->companyId()] = $this->seedAuthority($fixture, $access);
            $rows = $tx->run($access->scope, fn () => $this->seedPanelRows($db, $access));
            $surfaces[$access->companyId()] = $rows['surface_instances'][1];
        }
        $this->configureDeployment($db);
        $this->enableFeature($a->accountId());
        $facility = $this->app->make(FeedPublicationScopeFacility::class);
        $actors = $this->app->make(SocKitActor::class);
        $runner = $this->app->make(OwnerTransactionRunner::class);
        $fence = $this->app->make(MutationAuthorityFence::class);
        self::assertInstanceOf(FeedMutationAuthorityFence::class, $fence);
        self::assertSame($fence, $this->app->make(MutationAuthorityFence::class));
        self::assertInstanceOf(FeedOwnerTransactionRunner::class, $runner);
        self::assertInstanceOf(TariffGatedActionAuthorizer::class, $this->app->make(ActionAuthorizer::class));
        foreach (['feed_runtime' => 'tenant:http', 'feed_worker' => 'tenant:queue'] as $login => $purposeId) {
            if ($login === 'feed_worker') {
                $this->app['config']->set('database.connections.pgsql.username', $login);
                $this->app['config']->set('database.connections.pgsql.password', getenv('FLEXCRM_DB_PASSWORD_FEED_WORKER'));
                $this->app['db']->purge('pgsql');
                $db = $this->app['db']->connection('pgsql');
            }
            $purpose = new Purpose($purposeId);
            $pdo = $db->getPdo();
            $events = [];
            $expected = null;
            $db->beforeExecuting(static function (string $sql, array $bindings, Connection $owner) use (&$events, $pdo, $login, &$expected): void {
                if (str_starts_with($sql, 'SHOW transaction_isolation') || str_contains($sql, 'sck_surface_instances')) {
                    self::assertSame($pdo, $owner->getRawPdo());
                    self::assertSame(1, $owner->transactionLevel());
                    self::assertSame($login, $owner->scalar('SELECT session_user', useReadPdo: false));
                    self::assertSame($expected->companyId(), $owner->scalar("SELECT current_setting('flexcrm.company_id')", useReadPdo: false));
                    self::assertSame($expected->actorId(), $owner->scalar("SELECT current_setting('flexcrm.actor_id')", useReadPdo: false));
                    self::assertSame($expected->scope->activeRoleId, $owner->scalar("SELECT current_setting('flexcrm.active_role_id')", useReadPdo: false));
                    $events[] = str_starts_with($sql, 'SHOW') ? 'isolation' : 'surface';
                }
            });
            foreach ([$a, $b] as $access) {
                $expected = $access;
                $versions[$access->companyId()]['hierarchy_epoch'] = $fixture->table('org.tree_meta')->value('hierarchy_epoch');
                $signature = $this->sign($db, $access, $purpose, $versions[$access->companyId()]);
                self::assertSame(0, $db->transactionLevel());
                $failure = new \RuntimeException('rollback');
                try {
                    $facility->run($access, $purpose, $signature, function () use (
                        $a, $access, $login, $actors, $db, $pdo, $surfaces, $runner, $failure, &$events,
                    ): void {
                        $surface = new SurfaceRef(new PanelId(FeedPanelProvider::ID), new SurfaceKindId('flexcrm.company-feed'),
                            new HostEntityRef('company', $access->companyId()), new Incarnation(1));
                        $handle = $this->app->make(OperationHandles::class)->forSurface($surface);
                        self::assertEquals($handle->actor, $actors->reResolve($handle->actor->actor, $handle->actor->provenance));
                        self::assertSame($access->scope->activeRoleId, $handle->actor->generation);
                        self::assertSame($login === 'feed_worker' ? ContextProvenance::Worker : ContextProvenance::Http, $handle->actor->provenance);
                        self::assertSame($access->actorId(), ($handle->actor->onBehalfOf ?? $handle->actor->actor)->id);
                        $events = [];
                        $instance = $this->app->make(SurfaceInstances::class)->get($handle);
                        self::assertSame($surfaces[$access->companyId()], $instance->id);
                        self::assertSame(['isolation', 'surface'], $events);
                        self::assertSame(0, $db->transactionLevel());
                        self::assertSame($pdo, $db->getRawPdo());
                        $guard = $this->app->make(ActionAuthorizer::class);
                        foreach (['posts.create', 'sockit.surfaces.create', 'sockit.events.deliver'] as $action) {
                            self::assertFalse($guard->decide(new ActionRequest($handle->actor, $action, $surface))->isAllowed());
                        }
                        $foreign = new SurfaceRef($surface->panel, $surface->kind, new HostEntityRef('company', FeedPostgresFixture::id()), $surface->incarnation);
                        self::assertFalse($guard->decide(new ActionRequest($handle->actor, 'sockit.surfaces.get', $foreign))->isAllowed());
                        $foreignHandle = $this->app->make(OperationHandles::class)->forSurface($foreign);
                        $other = FeedPostgresFixture::connect($db, $login);
                        foreach ([[$db, $foreignHandle], [$other, $handle]] as [$wrongDb, $wrongHandle]) {
                            try {
                                $runner->read($wrongDb, $wrongHandle, null, static fn () => self::fail('Unverified owner reached work'));
                                self::fail('Owner admission did not fail');
                            } catch (\LogicException) {
                                self::assertSame(0, $wrongDb->transactionLevel());
                            }
                        }
                        $runner->transaction($db, $handle, null, function () use ($db, $pdo, $login, $access, $a, $failure, $surfaces): void {
                            self::assertSame(1, $db->transactionLevel());
                            self::assertSame($pdo, $db->getRawPdo());
                            self::assertSame($login, $db->scalar('SELECT current_user'));
                            self::assertSame($access->scope->activeRoleId, $db->scalar("SELECT current_setting('flexcrm.active_role_id')"));
                            self::assertSame($access->companyId(), $db->scalar("SELECT current_setting('flexcrm.company_id')"));
                            if ($access === $a) {
                                self::assertSame(1, $db->table('feed.sck_surface_instances')->where('id', $surfaces[$a->companyId()])->update(['revision' => 2]));
                                throw $failure;
                            }
                            self::assertFalse($db->table('feed.sck_surface_instances')->where('id', $surfaces[$a->companyId()])->exists());
                        });
                    });
                    self::assertNotSame($a, $access);
                } catch (\RuntimeException $exception) {
                    if ($exception !== $failure) {
                        throw $exception;
                    }
                    self::assertSame($a, $access);
                }
                self::assertSame(0, $db->transactionLevel());
                self::assertFalse($pdo->inTransaction());
                self::assertFalse($actors->reading());
                self::assertFalse($this->app->bound(FeedPublicationScopeFacility::ACTIVE));
                self::assertNull($db->scalar("SELECT nullif(current_setting('flexcrm.active_role_id', true),'')"));
                self::assertNull($db->scalar("SELECT nullif(current_setting('flexcrm.company_id', true),'')"));
            }
            $expected = $a;
            self::assertSame(1, $tx->run($a->scope, static fn () => $db->table('feed.sck_surface_instances')
                ->where('id', $surfaces[$a->companyId()])->value('revision')));
        }
    }

    public function testTheVerifiedReaderRejectsReplacedOrExpiredAuthorityAndLostTransport(): void
    {
        $db = $this->runtimeConnection();
        $access = FeedPostgresFixture::access($db, []);
        $this->configureDeployment($db);
        $facility = $this->app->make(FeedPublicationScopeFacility::class);
        $runner = $this->app->make(OwnerTransactionRunner::class);
        $purpose = new Purpose('tenant:http');
        $this->enableFeature($access->accountId());
        $fixture = $this->fixture($db);
        $versions = $this->seedAuthority($fixture, $access);
        $signature = $this->sign($db, $access, $purpose, $versions);
        $cache = $this->app['cache']->store('central');
        $routeKey = 'tenant-route:v1:'.$access->accountId();
        $route = $cache->get($routeKey);
        $refuse = static fn () => self::fail('Unverified authority reached work.');
        foreach (['role', 'expiry', 'signature', 'route', 'generation'] as $fault) {
            $candidate = $access;
            $grant = $signature;
            if ($fault === 'role') {
                $candidate = FeedPostgresFixture::access($db, [], $access->companyId(), $access->actorId());
            } elseif ($fault === 'expiry') {
                $grant['expires_at'] = time() - 1;
            } elseif ($fault === 'signature') {
                $cache->put($routeKey, ['signed_route' => ['signature' => 'bad'] + $route['signed_route']] + $route);
            } elseif ($fault === 'generation') {
                $cache->put($routeKey, ['recovery_generation' => str_repeat('f', 32)] + $route);
            } else {
                $cache->forget($routeKey);
            }
            try {
                $facility->run($candidate, $purpose, $grant, $refuse);
                self::fail("Invalid {$fault} admitted");
            } catch (\Tenant\Exceptions\TenantFailure) {
                self::assertFalse($this->app->bound(FeedPublicationScopeFacility::ACTIVE));
                self::assertSame(0, $db->transactionLevel());
            }
            $cache->put($routeKey, $route);
        }
        $surface = new SurfaceRef(new PanelId(FeedPanelProvider::ID), new SurfaceKindId('flexcrm.company-feed'),
            new HostEntityRef('company', $access->companyId()), new Incarnation(1));
        self::assertSame(1, $fixture->table('org.company_members')->where('user_id', $access->actorId())->update(['deleted_at' => now()]));
        $serializable = false;
        $db->getEventDispatcher()->listen(\Illuminate\Database\Events\TransactionBeginning::class,
            static function ($event) use (&$serializable, $db): void {
                if ($serializable && $db === $event->connection) {
                    $db->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
                }
            });
        try {
            $facility->run($access, $purpose, $signature, function () use ($runner, $db, $surface, &$serializable, $refuse): void {
                $handle = $this->app->make(OperationHandles::class)->forSurface($surface);
                $serializable = true;
                foreach (['read', 'transaction'] as $method) {
                    try {
                        $runner->$method($db, $handle, null, $refuse);
                        self::fail('Wrong isolation accepted.');
                    } catch (\LogicException $failure) {
                        self::assertStringContainsString('READ COMMITTED', $failure->getMessage());
                        self::assertSame(0, $db->transactionLevel());
                    }
                }
                $serializable = false;
                try {
                    $runner->read($db, $handle, null, $refuse);
                    self::fail('Revoked membership reached a callback.');
                } catch (\LogicException $failure) {
                    self::assertStringContainsString('stale', $failure->getMessage());
                }
                $db->disconnect();
                $runner->read($db, $handle, null, $refuse);
            });
            self::fail('Disconnected PDO was reused.');
        } catch (\LogicException) {
            self::assertNull($db->getRawPdo());
            self::assertFalse($this->app->bound(FeedPublicationScopeFacility::ACTIVE));
            self::assertFalse($this->app->bound(SocKitActor::READER));
        }
    }

    private function configureDeployment(Connection $db): void
    {
        $this->app['config']->set('cache.stores.central', ['driver' => 'array']);
        $this->app['config']->set('runtime.tenant_binding', (array) $db->selectOne(
            'SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton'));
    }

    /** Create only synthetic authority records on the owned test database. Never route Feed through this connection. */
    private function fixture(Connection $db): Connection
    {
        $config = TestGuardConfig::forPrefix('flexcrm');
        $host = $db->getConfig('host');
        $config->assertEnvironmentAndHost($host);
        $catalog = (new PostgresAdmin($host, (string) $db->getConfig('port'), $db->getDatabaseName(),
            (string) getenv('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: ''))->catalog();
        $owned = (new TestResourceGuard($config, $catalog))->assertOwnedDestructiveTarget($db->getDatabaseName());
        self::assertSame('account', $owned['kind']);

        return new PostgresConnection($catalog->pdo(), $db->getDatabaseName());
    }

    /** @return array<string, int|string> */
    private function seedAuthority(Connection $fixture, FeedAccess $access): array
    {
        $company = $access->companyId();
        $actor = $access->actorId();
        $role = $access->scope->activeRoleId;
        $account = $access->accountId();
        $session = FeedPostgresFixture::id();
        $assignment = FeedPostgresFixture::id();
        $label = 'c_'.str_replace('-', '', $company);
        $fixture->table('org.companies')->insert(['id' => $company, 'name' => 'Feed fixture', 'label' => $label,
            'path' => $label, 'kind' => 'legal_entity']);
        $fixture->table('org.users')->insert(['id' => $actor, 'full_name' => 'Feed', 'email' => $actor.'@example.test']);
        $fixture->table('org.company_members')->insert(['company_id' => $company, 'user_id' => $actor]);
        $fixture->table('access.roles')->insert(['id' => $role, 'account_id' => $account, 'company_id' => $company,
            'name' => 'Feed reader', 'code' => 'feed_'.str_replace('-', '', $role), 'scope_ceiling' => 'company']);
        $principal = ['principal_type' => 'user', 'principal_id' => $actor, 'company_id' => $company];
        $fixture->table('access.user_role_assignments')->insert($principal + ['id' => $assignment, 'role_id' => $role]);
        $fixture->table('access.active_role_sessions')->insert($principal + ['id' => $session, 'session_id' => $session,
            'user_id' => $actor, 'account_id' => $account, 'assignment_id' => $assignment, 'active_assignment_id' => $assignment,
            'session_key' => hash('sha256', $session), 'channel' => 'web_session', 'active_role_id' => $role,
            'bound_company_id' => $company, 'bound_role_revision' => 1]);
        $fixture->table('access.epoch_fence')->insertOrIgnore($principal);
        $epoch = $fixture->table('access.epoch_fence')->where($principal)->first();
        $fixture->table('org.entitlement_cache')->insertOrIgnore([
            'id' => 1, 'account_id' => $account, 'policy_epoch' => 3, 'base_plan_version' => 'fixture', 'org_mode' => 'holding',
            'payload_json' => '{}', 'payload_jcs' => '{}', 'key_id' => 'fixture', 'ed25519_sig' => str_repeat('0', 88),
            'issued_at' => now(), 'expires_at' => now()->addHour(), 'stale_until' => now()->addHours(2),
        ]);

        return ['session_id' => $session, 'assignment_id' => $assignment, 'role_revision' => 1, 'session_epoch' => 1,
            'access_epoch' => $epoch->access_epoch, 'org_scope_epoch' => $epoch->org_scope_epoch,
            'hierarchy_epoch' => $fixture->table('org.tree_meta')->value('hierarchy_epoch'), 'policy_epoch' => 3];
    }

    private function sign(Connection $db, FeedAccess $access, Purpose $purpose, array $versions): array
    {
        $scope = $access->scope;
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $this->app['config']->set('database.tenant_route_keys', ['k1' => rtrim(strtr($public, '+/', '-_'), '=')]);
        $this->app['config']->set('feed.surface_read_keys', ['k1' => $public]);
        $cache = $this->app['cache']->store('central');
        $jcs = new JcsCanonicalizer();
        $sign = static fn (array $data, string $domain = '') => base64_encode(sodium_crypto_sign_detached(
            $domain.$jcs->canonicalizeValue($data), sodium_crypto_sign_secretkey($pair)));
        $binding = ['resource_ref' => $scope->binding->resourceRef, 'incarnation' => $scope->incarnation,
            'route_revision' => $scope->binding->recoveryGeneration, 'recovery_generation' => $scope->binding->recoveryGeneration];
        $route = $binding + ['key_id' => 'k1', 'expires_at' => time() + 300, 'host' => $db->getConfig('host'),
            'database' => $db->getDatabaseName(), 'port' => (int) $db->getConfig('port'), 'cluster_id' => 'pg'];
        $route['signature'] = rtrim(strtr($sign($route, "tenant-route-descriptor/v1\0"), '+/', '-_'), '=');
        $cache->put('tenant-route:v1:'.$scope->accountId, $binding + ['state' => 'active', 'signed_route' => $route], 300);
        $grant = $versions + ['key_id' => 'k1', 'issued_at' => time(), 'expires_at' => time() + 50];
        $grant['signature'] = $sign($grant + [
            'aud' => 'feed.surface.read', 'action' => 'sockit.surfaces.get', 'purpose' => $purpose->id,
            'panel' => FeedPanelProvider::ID, 'installation' => $scope->accountId, 'host' => 'company:'.$scope->scopeId,
            'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation, 'resource_ref' => $scope->binding->resourceRef,
            'recovery_generation' => $scope->binding->recoveryGeneration, 'company_id' => $scope->scopeId,
            'company_mode' => $scope->scopeMode->value, 'visible_company_ids' => $scope->visibleScopeIds,
            'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId, 'active_role_slug' => $scope->activeRoleSlug,
            'on_behalf_of' => $purpose->id === 'tenant:queue' ? $scope->actorId : null,
            'member' => true, 'role_active' => true,
        ]);

        return $grant;
    }

    private function enableFeature(string $account): void
    {
        $config = $this->app['config'];
        TestGuardConfig::forPrefix('flexcrm')->assertEnvironmentAndHost($config->get('database.redis.central.host'));
        $config->set('database.redis.central.prefix', basename($this->keys).':');
        $pair = sodium_crypto_sign_keypair();
        mkdir($this->keys, 0700);
        file_put_contents($this->keys.'/keys.json', json_encode(['keys' => ['workspace' => [
            'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ]]], JSON_THROW_ON_ERROR));
        $now = time();
        $jcs = new JcsCanonicalizer();
        $snapshot = [
            'schema_version' => 1, 'account_id' => $account, 'policy_epoch' => 3,
            'key_id' => 'workspace', 'signing_alg' => 'Ed25519',
            'features' => ['soc.feed.enabled' => true, 'audit.webhooks.enabled' => true], 'limits' => (object) [],
            'issued_at' => date(DATE_ATOM, $now), 'expires_at' => date(DATE_ATOM, $now + 300),
        ];
        $snapshot['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached(
            'flexcrm:entitlement_snapshot:v1:'.$jcs->canonicalizeValue($snapshot), sodium_crypto_sign_secretkey($pair),
        ));
        sodium_memzero($pair);
        $redis = $this->app->make('redis')->connection('central');
        $redis->setex('ent:snap:v1:'.$account, 300, $jcs->canonicalizeValue($snapshot));
        $redis->setex('ent:epoch:v1:'.$account, 300, '3');
    }

    protected function tearDown(): void
    {
        if (is_file($this->keys.'/keys.json')) {
            unlink($this->keys.'/keys.json');
            rmdir($this->keys);
        }
        parent::tearDown();
    }

    public function testDoctorIsRegisteredAndRecognizesTheEnforcedFeedPanel(): void
    {
        self::assertSame('enforced', $this->app->make('config')->get('sockit.storage.rls_mode'));
        [$schema, $physical] = SocKitPanelMigration::compile($this->runtimeConnection());
        self::assertSame('feed', $physical->location->schema);
        $ddl = (new SnapshotDdl())->compile($schema->jsonSerialize(), $physical);
        self::assertEqualsCanonicalizing(array_map(static fn (string $name): string => '"feed"."sck_'.$name.'"', SocKitPanelMigration::TABLES), $ddl['tables']);
        $output = new BufferedOutput();
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $exit = $kernel->call('sockit:doctor', [
            '--panel' => FeedPanelProvider::ID, '--configuration-only' => true, '--json' => true,
        ], $output);
        $report = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit, json_encode($report, JSON_THROW_ON_ERROR));
        self::assertSame('configured', $report['status']);
        self::assertSame(FeedPanelProvider::ID, $report['panel']);
    }

    public function testAudienceReadersRunAsTheirDeclaredDefinerWithAnEmptyScope(): void
    {
        $db = $this->runtimeConnection();
        $row = $db->selectOne(<<<'SQL'
            SELECT pg_get_userbyid(proowner) AS owner,
                   feed.can_read_feed_audience_v1(NULL, 'holding.feed', NULL, NULL) AS audience,
                   feed.feed_department_matches_v1(NULL, NULL, NULL) AS department,
                   (SELECT count(*) FROM feed.search_feed_ids_v1('feed', 20)) AS posts,
                   (SELECT count(*) FROM feed.feed_announcement_audience_v1(NULL)) AS recipients
              FROM pg_proc WHERE oid = 'feed.can_read_feed_audience_v1(uuid,text,ext.ltree,uuid)'::regprocedure
            SQL);
        self::assertSame('org_tree_reader', $row->owner);
        self::assertFalse($row->audience);
        self::assertFalse($row->department);
        self::assertSame(0, (int) $row->posts);
        self::assertSame(0, (int) $row->recipients);
    }

    public function testEveryPanelTableHidesAnotherCompanyThroughPdo(): void
    {
        $db = $this->runtimeConnection();
        $origin = FeedPostgresFixture::access($db, []);
        $other = FeedPostgresFixture::access($db, [], actor: $origin->actorId(), account: $origin->accountId());
        $tx = $this->app->make(FeedTransaction::class);
        $probes = $tx->run($origin->scope, fn (): array => $this->seedPanelRows($db, $origin));
        self::assertSame(SocKitPanelMigration::TABLES, array_keys($probes));

        foreach ([[$origin, 1], [$other, 0]] as [$access, $count]) {
            $tx->run($access->scope, static function () use ($db, $probes, $count): void {
                $pdo = $db->getPdo();
                self::assertSame('feed_runtime', $pdo->query('SELECT current_user')->fetchColumn());
                foreach ($probes as $name => [$column, $id]) {
                    $statement = $pdo->prepare("SELECT count(*) FROM feed.sck_{$name} WHERE {$column} = ?");
                    $statement->execute([$id]);
                    self::assertSame($count, (int) $statement->fetchColumn(), $name);
                }
            });
        }
    }

    public function testNativeErasureRedactsAllThreeHistoricalRevisions(): void
    {
        $db = $this->runtimeConnection();
        $access = FeedPostgresFixture::access($db, []);
        $request = Request::create('/');
        $request->attributes->set(FeedAccess::class, $access);
        $this->app->instance('request', $request);
        $probes = $this->app->make(FeedTransaction::class)->run($access->scope, fn (): array => $this->seedPanelRows($db, $access));
        $postId = $probes['posts'][1];

        // A test-only erasure policy. The production read delegation cannot execute posts.erase.
        $tx = $this->app->make(FeedTransaction::class);
        $fixture = new class($tx, $db, $access) implements OwnerTransactionRunner, MutationAuthorityFence {
            public function __construct(private FeedTransaction $tx, private Connection $db, private FeedAccess $access) {}

            public function read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, \Closure $read): mixed
            {
                if ($connection !== $this->db || $handle->surface->host->value !== $this->access->companyId()) {
                    throw new \LogicException('Unexpected fixture connection or company.');
                }

                return $this->tx->run($this->access->scope, $read);
            }

            public function transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, \Closure $write): mixed
            {
                return $this->read($connection, $handle, $namespace, $write);
            }

            public function capture(OperationHandle $handle, MutationRequest $request): string
            {
                return $request->action === 'posts.erase' ? $this->access->actorId() : '';
            }

            public function recheck(OperationHandle $handle, MutationRequest $request, string $generation): AuthorizationDecision
            {
                return $this->db->transactionLevel() === 1 && $generation === $this->capture($handle, $request)
                    ? AuthorizationDecision::allow('fixed erase fixture') : AuthorizationDecision::deny('invalid erase fixture');
            }
        };
        $this->app->instance(OwnerTransactionRunner::class, $fixture);
        $this->app->instance(MutationAuthorityFence::class, $fixture);
        $this->app->instance(ActionAuthorizer::class, (new FakeActionAuthorizer())->allow('posts.erase'));
        $this->app->instance(TargetResolver::class, new ErasureFixtureTarget());
        $surface = new SurfaceRef(new PanelId(FeedPanelProvider::ID), new SurfaceKindId('flexcrm.company-feed'),
            new HostEntityRef('company', $access->companyId()), new Incarnation(1));
        $handle = $this->app->make(OperationHandles::class)->forSurface($surface);
        $audience = json_encode(AudienceSpec::direct($handle->actor->actor)->toWire(), JSON_THROW_ON_ERROR);
        $media = '[{"owner":"test","id":"fixture-media"}]';
        [$history, $columns] = $tx->run($access->scope, static function (Connection $owner) use ($postId, $audience, $media): array {
            $owner->table('feed.sck_posts')->where('id', $postId)->update([
                'revision' => 3, 'audience' => $audience, 'media_refs' => $media,
            ]);
            $revisions = $owner->table('feed.sck_post_revisions')->where('post_id', $postId);
            $revisions->update(['audience' => $audience, 'media_refs' => $media, 'reason' => 'private historical reason']);
            $first = (array) (clone $revisions)->first();
            foreach ([2, 3] as $revision) {
                $owner->table('feed.sck_post_revisions')->insert(array_replace($first, [
                    'id' => FeedPostgresFixture::id(), 'revision' => $revision, 'action' => 'edit', 'body' => 'Edit '.$revision,
                ]));
            }
            $columns = ['id', 'post_id', 'revision', 'actor_ref', 'action', 'created_at'];
            $history = $revisions->orderBy('revision')->get($columns)->all();

            return [$history, $columns];
        });

        $resource = new ResourceRef($surface->panel, ResourceKind::Post, $postId);
        $posts = $this->app->make(Posts::class);
        $revision = new Revision(3);
        $result = $posts->erase($handle, $resource, new CommandEnvelope(
            new CommandKey(FeedPostgresFixture::id()),
            new CommandNamespace($handle->actor->installation, $surface->panel, 'feed.qualification', 'posts.erase'),
            $posts->eraseDigest($handle, $resource, $revision),
            $revision,
        ));
        self::assertTrue($result->operation->isSuccess(), $result->operation->problem?->value ?? '');
        $tx->run($access->scope, static function (Connection $owner) use ($history, $columns, $postId): void {
            $revisions = $owner->table('feed.sck_post_revisions')->where('post_id', $postId)->orderBy('revision');
            self::assertEquals($history, $revisions->limit(3)->get($columns)->all());
            $post = $owner->table('feed.sck_posts')->where('id', $postId)->first();
            self::assertNull($post->body);
            self::assertSame('erased', $post->content_state);
            self::assertNotNull($post->erased_at);
            self::assertSame('[]', $post->media_refs);
            $redacted = $revisions->limit(4)->get()->all();
            self::assertCount(4, $redacted);
            self::assertSame('erase', $redacted[3]->action);
            foreach ($redacted as $row) {
                self::assertNull($row->body);
                self::assertNull($row->reason);
                self::assertSame('[]', $row->media_refs);
            }
        });
    }

    /** @return array<string,array{string,string}> */
    private function seedPanelRows(Connection $db, FeedAccess $access): array
    {
        $id = FeedPostgresFixture::id(...);
        $company = $access->companyId();
        $actor = 'user:'.$access->actorId();
        $now = $db->raw('statement_timestamp()');
        $surface = ['installation' => $access->accountId(), 'panel' => FeedPanelProvider::ID,
            'host_type' => 'company', 'host_key' => $company];
        $kernel = $surface + ['kind' => 'flexcrm.company-feed', 'incarnation' => 1];
        $entity = $surface + ['surface_kind' => 'flexcrm.company-feed', 'surface_incarnation' => 1];
        $dates = ['created_at' => $now, 'updated_at' => $now];
        $group = $id();
        $post = $id();
        $instance = $id();
        $digest = static fn (string $value): string => hash('sha256', $value);
        $reaction = $entity + ['target_type' => 'post', 'target_key' => $post, 'target_incarnation' => 1,
            'reaction_kind' => 'like', 'revision' => 1] + $dates;

        $rows = [
            'surface_instances' => $kernel + ['id' => $instance, 'lifecycle' => 'live', 'revision' => 1,
                'source_generation' => 1, 'privacy_generation' => 1] + $dates,
            'receipts' => ['id' => $id(), 'namespace' => 'p63', 'command_key' => $id(), 'actor_ref' => $actor,
                'actor_kind' => 'person', 'digest' => 'sha256:'.$digest($post),
                'guard_context' => json_encode(['surface' => ['host' => 'company:'.$company]], JSON_THROW_ON_ERROR)],
            'outbox' => $kernel + ['id' => $id(), 'source_generation' => '1', 'event_id' => $id(),
                'digest' => 'sha256:'.$digest($post), 'envelope' => '{}', 'deliveries' => '{}'],
            'tombstones' => array_replace($kernel, ['incarnation' => 2]) + [
                'surface_id' => $instance, 'max_revision' => 2, 'source_generation' => 1, 'deleted_at' => $now,
            ],
            'groups' => array_replace($entity, ['host_type' => 'group', 'host_key' => $company.':'.$group,
                'surface_kind' => 'flexcrm.group-feed']) + ['id' => $group, 'surface_digest' => $digest($group), 'name' => 'Group',
                'join_policy' => 'invite', 'revision' => 1, 'membership_generation' => 1] + $dates,
            'group_members' => ['id' => $id(), 'group_id' => $group, 'actor_ref' => $actor, 'actor_digest' => $digest($actor),
                'state' => 'active', 'revision' => 1] + $dates,
            'posts' => $entity + ['id' => $post, 'surface_digest' => $digest($instance), 'author_ref' => $actor,
                'revision' => 1, 'privacy_revision' => 1, 'visibility' => 'visible', 'publication_state' => 'published',
                'content_state' => 'retained', 'body' => 'Company material', 'media_refs' => '[]', 'audience' => '{}',
                'safety_generation' => 1, 'consent_generation' => 1, 'published_at' => $now] + $dates,
            'post_revisions' => ['id' => $id(), 'post_id' => $post, 'revision' => 1, 'actor_ref' => $actor, 'action' => 'create',
                'publication_state' => 'published', 'visibility' => 'visible', 'audience' => '{}', 'privacy_revision' => 1,
                'body' => 'Company material', 'media_refs' => '[]', 'created_at' => $now],
            'reactions' => $reaction + ['id' => $id(), 'identity_digest' => $digest('reaction:'.$post), 'active' => true, 'actor_ref' => $actor],
            'reaction_counts' => $reaction + ['id' => $id(), 'identity_digest' => $digest('count:'.$post), 'count' => 1],
        ];
        $probes = [];
        foreach ($rows as $name => $columns) {
            $db->table('feed.sck_'.$name)->insert($columns);
            $key = $name === 'tombstones' ? 'surface_id' : 'id';
            $probes[$name] = [$key, $columns[$key]];
        }

        return $probes;
    }
}

final class ErasureFixtureTarget implements TargetResolver, TargetWriteFence
{
    public function resolve(ActorContext $actor, SurfaceRef $surface, TargetRef $target): TargetResolution
    {
        $allowed = AudienceVerdict::allow('audience.allowed.contour_live');

        return new TargetResolution($surface, $target, $actor->installation, $allowed, $allowed,
            TargetLifecycle::Live, new Revision(1), 'fixture');
    }

    public function recheck(OperationHandle $handle, TargetResolution $resolved): AuthorizationDecision
    {
        return $handle->surface->equals($resolved->surface) && $handle->surface->host->equals($resolved->target->host)
            ? AuthorizationDecision::allow('fixture')
            : AuthorizationDecision::deny('fixture');
    }
}
