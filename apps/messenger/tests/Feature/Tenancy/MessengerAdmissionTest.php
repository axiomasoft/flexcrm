<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger\Feature\Tenancy;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexCrm\Messenger\MessengerAdmission;
use FlexCrm\Messenger\MessengerAdmissionProof;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\Routing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class MessengerAdmissionTest extends TestCase
{
    public function testDiscussionBadgesOnlyAdmitTheExactReadOperation(): void
    {
        $permission = new \ReflectionMethod(MessengerAdmission::class, 'permission');
        $path = '/api/v1/discussions/badges';
        self::assertSame('messenger.channel.read', $permission->invoke(null, 'GET', $path));
        self::assertNull($permission->invoke(null, 'POST', $path));
        self::assertNull($permission->invoke(null, 'GET', $path.'/extra'));
    }

    public function testTaskLinkReadsRequireExactMessageReadPermission(): void
    {
        $permission = new \ReflectionMethod(MessengerAdmission::class, 'permission');
        $channel = UuidV7::generate();
        $message = UuidV7::generate();
        foreach (['/api/v1/comms/channels/'.$channel, '/api/v1/discussions/task/'.$channel,
            '/api/v1/comms/discussions/task/'.$channel] as $base) {
            $path = $base.'/messages/'.$message.'/task-links';
            self::assertSame('messenger.channel.read', $permission->invoke(null, 'GET', $path));
            self::assertNull($permission->invoke(null, 'POST', $path));
            self::assertNull($permission->invoke(null, 'GET', $path.'/extra'));
        }
    }

    public function testChannelActionRoutesRequireTheirOwnPermission(): void
    {
        $permission = new \ReflectionMethod(MessengerAdmission::class, 'permission');
        $channel = UuidV7::generate();
        $message = UuidV7::generate();
        $base = '/api/v1/comms/channels/'.$channel;
        foreach ([
            ['POST', '/api/v1/comms/channels', 'messenger.channel.create'],
            ['POST', '/api/v1/comms/direct', 'messenger.channel.create'],
            ['GET', $base.'/members', 'messenger.channel.read'],
            ['GET', $base.'/messages/search', 'messenger.channel.search'],
            ['PATCH', $base.'/messages/'.$message, 'messenger.message.edit'],
            ['DELETE', $base.'/messages/'.$message, 'messenger.message.delete'],
            ['PUT', $base.'/members/'.$message, 'messenger.channel.membership'],
            ['PUT', $base.'/messages/'.$message.'/reactions', 'messenger.message.react'],
            ['PUT', '/api/v1/discussions/task/'.$channel.'/messages/'.$message.'/reactions', 'messenger.message.react'],
            ['POST', $base.'/messages/'.$message, null],
            ['PATCH', $base.'/messages/'.$message.'/reactions', null],
        ] as [$method, $path, $expected]) {
            self::assertSame($expected, $permission->invoke(null, $method, $path), $method.' '.$path);
        }
    }

    public function testPreferencesAdmissionAcceptsOnlyPublishedMethodsAndPaths(): void
    {
        $permission = new \ReflectionMethod(MessengerAdmission::class, 'permission');
        $base = '/api/v1/notifications/preferences';
        $id = UuidV7::generate();
        foreach ([['GET', $base], ['PUT', $base], ['POST', "$base/preview"], ['POST', "$base/test"], ['GET', "$base/tests/$id"]] as [$method, $path]) {
            self::assertSame('notifications.preferences.manage', $permission->invoke(null, $method, $path));
        }
        foreach ([['POST', $base], ['DELETE', $base], ['GET', "$base/test"], ['POST', "$base/tests/$id"], ['GET', "$base/tests/invalid"]] as [$method, $path]) {
            self::assertNull($permission->invoke(null, $method, $path));
        }
    }

    public function testTwoKernelsAndLocalFenceBeforeCollectionRead(): void
    {
        $previous = Container::getInstance();
        $origin = getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        $policyDir = getenv('MESSENGER_ENTITLEMENT_KEY_DIR');
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', <<<'PHP'
            require 'tools/vendor/autoload.php';
            (new PHPUnit\TextUI\Configuration\Builder())->build(['phpunit', '--no-configuration']);
            require 'apps/crm/vendor/autoload.php';
            require 'apps/crm/tests/Feature/Tenancy/MessengerAdmissionTest.php';
            FlexCrm\Tests\CrmCore\Feature\Tenancy\MessengerAdmissionTest::serve();
            PHP], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, dirname(__DIR__, 5),
            array_replace(getenv(), [
                'DB_USERNAME' => 'crm_core_runtime', 'DB_PASSWORD' => getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'),
                'TEST_SERVICE_PATH' => dirname(__DIR__, 5).'/apps/crm',
                'TEST_FRAMEWORK_AUTOLOAD' => dirname(__DIR__, 5).'/apps/crm/vendor/autoload.php',
                'APP_PACKAGES_CACHE' => getenv('APP_PACKAGES_CACHE').'.crm',
                'APP_SERVICES_CACHE' => getenv('APP_SERVICES_CACHE').'.crm',
            ]));
        try {
            $fixture = json_decode(fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            $database = $fixture['database'];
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
            putenv('FLEXCRM_CRM_WIRE_ORIGIN='.$fixture['origin']);
            putenv('FLEXCRM_CRM_WIRE_CA='.$fixture['mount'].'/ca.pem');
            putenv('MESSENGER_ENTITLEMENT_KEY_DIR='.$fixture['policy_keys']);
            $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $kernel = $app->make(Kernel::class);
            $kernel->bootstrap();
            $app['config']->set([
                'runtime.tenant_binding' => $fixture['binding'], 'messenger.wire_key_directory' => $fixture['mount'],
                'database.redis.central.prefix' => 'messenger_admission_'.bin2hex(random_bytes(8)).'_',
                'database.connections.pgsql.url' => null,
                'database.connections.pgsql.host' => $host,
                'database.connections.pgsql.port' => $port,
                'database.connections.pgsql.database' => $database,
            ]);
            $redis = $app['redis']->connection('central');
            $account = $fixture['binding']['account_id'];
            $redis->setex('ent:snap:v1:'.$account, 60, $fixture['policy']);
            $redis->setex('ent:epoch:v1:'.$account, 60, '1');
            $app['db']->purge('pgsql');
            $identity = $app['db']->connection('pgsql')->getPdo()->query(<<<'SQL'
                SELECT current_database() AS database_name, session_user AS runtime_role, oid
                FROM pg_catalog.pg_database WHERE datname = current_database()
                SQL)->fetch(\PDO::FETCH_ASSOC);
            self::assertSame($database, $identity['database_name'] ?? null);
            self::assertSame('messenger_runtime', $identity['runtime_role'] ?? null);
            self::assertSame($owned['oid'], (int) ($identity['oid'] ?? 0));
            self::assertTrue($kernel->hasMiddleware(MessengerAdmission::class));
            $observed = [];
            $reads = 0;
            $app['events']->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$reads): void {
                if (str_contains($event->sql, 'channel_scopes')) {
                    ++$reads;
                }
            });
            $app['events']->listen(Routing::class, function (Routing $event) use ($app, &$observed, $fixture): void {
                $access = $event->request->attributes->get(MessengerAccess::class);
                self::assertInstanceOf(MessengerAccess::class, $access);
                self::assertSame($access->actorId, $access->wireClaims['actor_id']);
                self::assertSame($fixture['company'], $access->wireClaims['company_id']);
                self::assertSame($fixture['role'], $access->wireClaims['active_role_id']);
                self::assertSame('auditor', $access->wireClaims['active_role_slug']);
                self::assertSame('messenger', $access->wireClaims['issuer_cell']);
                self::assertSame('crm', $access->wireClaims['audience_cell']);
                foreach (['role_revision', 'policy_epoch', 'org_epoch', 'access_epoch'] as $epoch) {
                    self::assertGreaterThan(0, $access->wireClaims[$epoch]);
                }
                self::assertSame(['comms.messenger.enabled', 'messenger.channel.read'], $access->capabilities);
                self::assertSame($fixture['company'], $access->companyId);
                self::assertSame($fixture['role'], $access->scope->activeRoleId);
                self::assertSame('auditor', $access->scope->activeRoleSlug);
                self::assertSame([$access->companyId], $access->scope->visibleScopeIds);
                $db = $app['db']->connection('pgsql');
                self::assertSame(0, $db->transactionLevel());
                $proof = $app->make(MessengerAdmissionProof::class);
                self::assertSame($access, $proof->access);
                try {
                    $proof->assertCurrent($db, $access->scope);
                    self::fail('Accepted an unscoped connection');
                } catch (AccessDeniedHttpException) {
                    self::assertSame(0, $db->transactionLevel());
                }
                $observed[] = $proof;
            });
            $make = static fn (string $method = 'GET'): Request => Request::create('/api/v1/comms/channels', $method, server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
            ]);
            $clean = static function (Request $request) use ($app): void {
                self::assertFalse($request->attributes->has(ScopeContext::class));
                self::assertFalse($request->attributes->has(MessengerAccess::class));
                self::assertFalse($app->bound(MessengerAdmissionProof::class));
                self::assertFalse($request->attributes->has(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
                self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
                self::assertSame(0, $app['db']->connection('pgsql')->transactionLevel());
            };

            self::assertSame(403, $kernel->handle($make('POST'))->getStatusCode());
            $unknown = Request::create('/api/v1/comms/unrecognized', 'GET');
            $unknown->headers->replace($make()->headers->all());
            self::assertSame(403, $kernel->handle($unknown)->getStatusCode());
            $clean($unknown);
            putenv('FLEXCRM_CRM_WIRE_CA');
            self::assertSame(403, $kernel->handle($make())->getStatusCode());
            putenv('FLEXCRM_CRM_WIRE_CA='.$fixture['mount'].'/ca.pem');
            $request = $make();
            fwrite($pipes[0], "admit\n");
            $response = $kernel->handle($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            self::assertSame(['data' => []],
                json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $clean($request);
            self::assertCount(1, $observed);
            self::assertSame(1, $reads);

            foreach (['replay', 'tamper', 'permission', 'wrong-company', 'wrong-role'] as $mode) {
                $request = $make();
                if ($mode === 'wrong-company') {
                    $request->headers->set('FlexCrm-Company-Id', UuidV7::generate());
                } elseif ($mode === 'wrong-role') {
                    $request->headers->set('FlexCrm-Active-Role', UuidV7::generate());
                }
                fwrite($pipes[0], $mode."\n");
                self::assertSame(403, $kernel->handle($request)->getStatusCode(), $mode);
                $clean($request);
                self::assertCount(1, $observed);
            }

            $create = Request::create('/api/v1/comms/channels', 'POST', content: '{}');
            $create->headers->replace($make()->headers->all());
            $create->headers->set('Content-Type', 'application/json');
            fwrite($pipes[0], "create-granted\n");
            $response = $app->make(MessengerAdmission::class)->handle($create, static function (Request $request) use ($app) {
                $access = $request->attributes->get(MessengerAccess::class);
                self::assertContains('messenger.channel.create', $access->capabilities);
                self::assertContains('comms.channel.create', $access->capabilities);
                self::assertContains('messenger.channel.read', $access->capabilities);
                $app->make(MessengerTransaction::class)->run($access->scope, static function (Connection $db): void {
                    self::assertSame('messenger.channel.create', $db->scalar("SELECT current_setting('messenger.admission_permission')", [], false));
                });
                return new \Symfony\Component\HttpFoundation\Response('', 204);
            });
            self::assertSame(204, $response->getStatusCode());
            $clean($create);

            foreach (['duplicate-grants', 'unknown-grant'] as $mode) {
                $request = Request::create('/api/v1/comms/discussions/resolve', 'POST', content: '{}');
                $request->headers->replace($make()->headers->all());
                $request->headers->set('Content-Type', 'application/json');
                fwrite($pipes[0], $mode."\n");
                self::assertSame(403, $kernel->handle($request)->getStatusCode(), $mode);
                $clean($request);
                self::assertCount(1, $observed);
            }

            foreach (['If-Match', 'Idempotency-Key', 'Authorization', 'query', 'method'] as $field) {
                $request = $make();
                fwrite($pipes[0], "admit\n");
                try {
                    $app->make(MessengerAdmission::class)->handle($request, static function (Request $request) use ($app, $field): never {
                        $access = $request->attributes->get(MessengerAccess::class);
                        match ($field) {
                            'query' => $request->query->set('after', UuidV7::generate()),
                            'method' => $request->setMethod('POST'),
                            default => $request->headers->set($field, 'changed'),
                        };
                        $app->make(MessengerTransaction::class)->run($access->scope, static fn () => self::fail('Changed request reached SQL work'));
                        self::fail('Missing verification');
                    });
                    self::fail('Changed request accepted');
                } catch (AccessDeniedHttpException) {
                    $clean($request);
                }
            }

            $request = $make();
            fwrite($pipes[0], "throw\n");
            try {
                $app->make(MessengerAdmission::class)->handle($request, static function (Request $request) use ($app, $pipes): never {
                    $access = $request->attributes->get(MessengerAccess::class);
                    $versions = json_decode(fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
                    $app->make(MessengerTransaction::class)->run($access->scope, static function (Connection $db) use ($app, $access, $versions): never {
                        self::assertSame($app['db']->connection('pgsql')->getRawPdo(), $db->getRawPdo());
                        self::assertSame('messenger_runtime', $db->scalar('SELECT session_user', [], false));
                        self::assertSame($access->companyId, $db->scalar("SELECT current_setting('flexcrm.company_id')", [], false));
                        self::assertFalse($db->scalar("SELECT has_table_privilege(session_user, 'access.roles', 'SELECT')", [], false));
                        self::checkPermissionFence($db, $access->scope, $versions);
                        throw new RuntimeException('downstream');
                    });
                    self::fail('Missing callback');
                });
                self::fail('Downstream exception swallowed');
            } catch (RuntimeException $error) {
                self::assertSame('downstream', $error->getMessage());
            }
            $clean($request);
            fwrite($pipes[0], "admit\n");
            $request = $make();
            self::assertSame(200, $kernel->handle($request)->getStatusCode());
            $clean($request);

            self::assertSame(2, $reads);
            // Each owner-side change happens after signing and before delivery to Messenger.
            $count = count($observed);
            foreach (['lock', 'session', 'access', 'scope', 'hierarchy', 'policy', 'revoke', 'after-revoke'] as $mode) {
                $request = $make();
                fwrite($pipes[0], $mode."\n");
                self::assertSame(403, $kernel->handle($request)->getStatusCode(), $mode);
                $clean($request);
                if ($mode !== 'after-revoke') {
                    ++$count;
                }
                self::assertCount($count, $observed, $mode);
                self::assertSame(2, $reads, $mode);
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            putenv($origin === false ? 'FLEXCRM_CRM_WIRE_ORIGIN' : 'FLEXCRM_CRM_WIRE_ORIGIN='.$origin);
            putenv($ca === false ? 'FLEXCRM_CRM_WIRE_CA' : 'FLEXCRM_CRM_WIRE_CA='.$ca);
            putenv($policyDir === false ? 'MESSENGER_ENTITLEMENT_KEY_DIR' : 'MESSENGER_ENTITLEMENT_KEY_DIR='.$policyDir);
            HandleExceptions::flushState($this);
            Container::setInstance($previous);
        }
        self::assertSame(0, $exit);
    }

    private static function checkPermissionFence(Connection $db, ScopeContext $scope, array $versions): void
    {
        $statement = $db->getRawPdo()->prepare(<<<'SQL'
            SELECT access.verify_messenger_admission_v1(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL);
        $check = static function (string $permission) use ($statement, $scope, $versions): bool {
            self::assertTrue($statement->execute([
                $scope->accountId, $scope->scopeId, $scope->actorId, $scope->activeRoleId,
                $versions['session_id'], $versions['assignment_id'], $versions['role_revision'], $versions['session_epoch'],
                $versions['access_epoch'], $versions['org_scope_epoch'], $versions['hierarchy_epoch'], $versions['policy_epoch'],
                $permission, $scope->incarnation, $scope->binding->recoveryGeneration,
            ]));

            return $statement->fetchColumn();
        };
        self::assertTrue($check('messenger.channel.read'));
        self::assertFalse($check('notifications.inbox.view'));
        foreach (['notifications.inbox.view' => true, 'messenger.message.whisper' => false] as $permission => $allowed) {
            $db->scalar("SELECT set_config('messenger.admission_permission', ?, true)", [$permission], false);
            self::assertSame($allowed, $check($permission));
        }
    }
}
