<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use Closure;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\OrgStructure\Application\DepartmentTreeService;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Infrastructure\Outbox\OutboxOrgEventPublisher;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgDepartmentMemberRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgDepartmentRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Modules\OrgStructure\Infrastructure\UuidV7Generator;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 5).'/packages/runtime/src/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $roots = [
        'FlexCrm\\Modules\\OrgStructure\\' => dirname(__DIR__, 5).'/modules/crm-core/OrgStructure/src/',
        'FlexCrm\\Modules\\Provisioning\\' => dirname(__DIR__, 5).'/modules/control-plane/Provisioning/src/',
        'FlexCrm\\DbVerify\\' => dirname(__DIR__, 5).'/tools/db-verify/src/',
    ];
    foreach ($roots as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $file = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }
});

final class OrgDepartmentManyToManyTest extends TestCase
{
    #[Group('unit')]
    public function test_assign_member_rejects_invalid_role_and_emits_added_and_role_changed_events(): void
    {
        $events = [];
        $tx = $this->createStub(OrgTransactionPort::class);
        $tx->method('run')->willReturnCallback(static fn (callable $fn) => $fn());
        $tx->method('acquireAdvisoryXactLock')->willReturn(true);
        $deptRepo = $this->createStub(DepartmentRepositoryPort::class);
        $deptRepo->method('currentOrgEpoch')->willReturn(7);

        $memberRepo = new class implements DepartmentMemberRepositoryPort {
            /** @var array<string, DepartmentMemberRecord> */
            private array $rows = [];

            private int $sequence = 0;

            public function upsertMember(string $id, string $companyId, string $departmentId, string $userId, string $role, bool $isPrimary): array
            {
                $k = $departmentId.':'.$userId;
                $prev = $this->rows[$k] ?? null;
                $rec = new DepartmentMemberRecord($prev?->id ?? $id, $companyId, $departmentId, $userId, $role, $isPrimary);
                $this->rows[$k] = $rec;

                return ['record' => $rec, 'created' => $prev === null, 'previousRole' => $prev?->role];
            }

            public function nextEventSequence(string $companyId, string $userId): int
            {
                return ++$this->sequence;
            }

            public function deleteMember(string $companyId, string $departmentId, string $userId): bool
            {
                return true;
            }
        };

        $outbox = new class($events) implements OrgOutboxPort {
            /** @param list<array{string, int}> $events */
            public function __construct(public array &$events) {}

            public function publish(OrgActorContext $context, DomainEvent $event, int $orderingSeq, int $revision, ?string $scopeId = null, array $consumers = []): void
            {
                $this->events[] = [$event->eventType(), $orderingSeq];
            }
        };

        $svc = new DepartmentTreeService($tx, $deptRepo, $memberRepo, $outbox, new UuidV7Generator());
        $ctx = new OrgActorContext(
            '0194f3a0-0001-7000-8000-000000000010',
            '0194f3a0-0001-7000-8000-000000000011',
            'scoped',
            '0194f3a0-0001-7000-8000-000000000012',
            '0194f3a0-0001-7000-8000-000000000013',
        );

        $added = $svc->assignMember($ctx, $ctx->companyId, '0194f3a0-0001-7000-8000-000000000021', $ctx->actorId, 'head', true);
        self::assertSame('head', $added->role);
        self::assertTrue($added->isPrimary);

        $promoted = $svc->assignMember($ctx, $ctx->companyId, '0194f3a0-0001-7000-8000-000000000021', $ctx->actorId, 'deputy', true);
        self::assertSame('deputy', $promoted->role);
        self::assertSame([['org.department_member.added', 1], ['org.department_member.role_changed', 2]], $events);

        $this->expectException(OrgValidationException::class);
        $svc->assignMember($ctx, $ctx->companyId, '0194f3a0-0001-7000-8000-000000000021', $ctx->actorId, 'superuser', false);
    }

    #[Group('unit')]
    public function test_outbox_rejects_human_and_ai_actor_without_active_role(): void
    {
        $publisher = new OutboxOrgEventPublisher(new PgConnectionResolver(
            static fn () => throw new RuntimeException('Invalid provenance reached the database.'),
        ));
        $accountId = UuidV7::generate();
        $companyId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $event = new OrgDomainEvent(
            UuidV7::generate(), 'org.department_member.added', new \DateTimeImmutable(), 'org:department_member:'.$companyId.':'.$actorId, [],
        );

        foreach (['human', 'ai_agent'] as $type) {
            try {
                $publisher->publish(new OrgActorContext($accountId, $companyId, 'scoped', $actorId, actorType: $type),
                    $event, 1, 1, $companyId);
                self::fail('The outbox accepted an attributable event without an active role.');
            } catch (OrgValidationException $error) {
                self::assertSame(422, $error->status);
            }
        }
    }

    #[Group('pg-integration')]
    public function test_user_assigned_to_3_departments_with_single_primary_and_23505_on_second_primary(): void
    {
        $this->withOrgDatabase(function (Connection $db, PDO $dbaPdo, Connection $maintenance): void {
            $accountId = UuidV7::generate();
            $companyId = UuidV7::generate();
            $companyLabel = OrgIdentifier::companyLabel($companyId);
            $userId = UuidV7::generate();
            $roleId = UuidV7::generate();

            $maintenance->transaction(static function () use ($maintenance, $accountId, $companyId, $companyLabel, $userId): void {
                $maintenance->unprepared('SET LOCAL ROLE crm_core_maintenance');
                $maintenance->selectOne(
                    "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                            pg_catalog.set_config('flexcrm.company_id', ?, true),
                            pg_catalog.set_config('flexcrm.company_mode', 'system', true),
                            pg_catalog.set_config('flexcrm.actor_id', ?, true)",
                    [$accountId, $companyId, $userId],
                    false,
                );
                $maintenance->insert(
                    "INSERT INTO org.org_users (id, email, full_name) VALUES (?, 'member@acme.ru', 'Member User')",
                    [$userId],
                );
                $maintenance->insert(
                    "INSERT INTO org.org_companies (id, parent_company_id, label, path, kind, name, is_holding_root, is_primary)
                     VALUES (?, NULL, ?, ?::ext.ltree, 'holding_root', 'Acme Co', true, true)",
                    [$companyId, $companyLabel, $companyLabel],
                );
                $maintenance->insert(
                    'INSERT INTO org.org_company_members (company_id, user_id, is_default) VALUES (?, ?, true)',
                    [$companyId, $userId],
                );
            });

            $resolver = new PgConnectionResolver($db);
            $tx = new PgOrgTransactionManager($resolver, $db->transaction(...), new TenantSqlGuard());
            $deptSvc = new DepartmentTreeService(
                $tx,
                new PgDepartmentRepository($resolver),
                new PgDepartmentMemberRepository($resolver),
                new OutboxOrgEventPublisher($resolver),
                new UuidV7Generator(),
            );
            $ctx = new OrgActorContext($accountId, $companyId, 'scoped', $userId, $roleId);

            [$d1, $d2, $d3] = $db->transaction(static function () use ($db, $deptSvc, $ctx, $accountId, $companyId, $userId, $roleId): array {
                $db->selectOne(
                    "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                            pg_catalog.set_config('flexcrm.company_id', ?, true),
                            pg_catalog.set_config('flexcrm.company_mode', 'scoped', true),
                            pg_catalog.set_config('flexcrm.actor_id', ?, true),
                            pg_catalog.set_config('flexcrm.active_role_id', ?, true),
                            pg_catalog.set_config('flexcrm.active_role_slug', 'owner', true),
                            pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)",
                    [$accountId, $companyId, $userId, $roleId, '{'.$companyId.'}'],
                    false,
                );
                $d1 = $deptSvc->createDepartment($ctx, $companyId, 'Engineering');
                $d2 = $deptSvc->createDepartment($ctx, $companyId, 'Security');
                $d3 = $deptSvc->createDepartment($ctx, $companyId, 'QA');

                // Assign 1 user to 3 departments: head in 1 (primary), member in 2 (non-primary)
                $deptSvc->assignMember($ctx, $companyId, $d1->id, $userId, 'head', true);
                $deptSvc->assignMember($ctx, $companyId, $d2->id, $userId, 'member', false);
                $deptSvc->assignMember($ctx, $companyId, $d3->id, $userId, 'member', false);

                return [$d1, $d2, $d3];
            });

            $count = (int) $dbaPdo->query("SELECT count(*) FROM org.org_department_members WHERE company_id = '{$companyId}' AND user_id = '{$userId}'")->fetchColumn();
            $primaries = (int) $dbaPdo->query("SELECT count(*) FROM org.org_department_members WHERE company_id = '{$companyId}' AND user_id = '{$userId}' AND is_primary = true")->fetchColumn();
            self::assertSame(3, $count);
            self::assertSame(1, $primaries);

            $sequences = $dbaPdo->prepare(
                'SELECT ordering_seq, actor_type, actor_id, active_role_id FROM integration.events WHERE ordering_key = ? ORDER BY ordering_seq',
            );
            $sequences->execute(['org:department_member:'.$companyId.':'.$userId]);
            $events = $sequences->fetchAll(PDO::FETCH_ASSOC);
            self::assertSame([1, 2, 3], array_map('intval', array_column($events, 'ordering_seq')));
            foreach ($events as $event) {
                self::assertSame('human', $event['actor_type']);
                self::assertSame($userId, $event['actor_id']);
                self::assertSame($roleId, $event['active_role_id']);
            }

            // Second is_primary = true in the same company fails SQLSTATE 23505
            try {
                $db->transaction(static function () use ($db, $deptSvc, $ctx, $accountId, $companyId, $userId, $roleId, $d2): void {
                    $db->selectOne(
                        "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                                pg_catalog.set_config('flexcrm.company_id', ?, true),
                                pg_catalog.set_config('flexcrm.company_mode', 'scoped', true),
                                pg_catalog.set_config('flexcrm.actor_id', ?, true),
                                pg_catalog.set_config('flexcrm.active_role_id', ?, true),
                                pg_catalog.set_config('flexcrm.active_role_slug', 'owner', true),
                                pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)",
                        [$accountId, $companyId, $userId, $roleId, '{'.$companyId.'}'],
                        false,
                    );
                    $deptSvc->assignMember($ctx, $companyId, $d2->id, $userId, 'deputy', true);
                });
                self::fail('Expected SQLSTATE 23505 on duplicate is_primary = true.');
            } catch (QueryException $e) {
                self::assertSame('23505', (string) $e->getCode());
            }

            // Verify L2-17 ON DELETE SET NULL (department_id) preserves org_invitations.company_id
            $invId = UuidV7::generate();
            $db->transaction(static function () use ($db, $accountId, $companyId, $userId, $invId, $d3, $roleId): void {
                $db->selectOne(
                    "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                            pg_catalog.set_config('flexcrm.company_id', ?, true),
                            pg_catalog.set_config('flexcrm.company_mode', 'scoped', true),
                            pg_catalog.set_config('flexcrm.actor_id', ?, true),
                            pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)",
                    [$accountId, $companyId, $userId, '{'.$companyId.'}'],
                    false,
                );
                $db->insert(
                    "INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash, intended_role_id, department_id, invited_by_user_id, expires_at)
                     VALUES (?, ?, 'invite@acme.ru', decode(?, 'hex'), ?, ?, ?, clock_timestamp() + interval '1 day')",
                    [$invId, $companyId, bin2hex(random_bytes(32)), $roleId, $d3->id, $userId],
                );
                $db->delete('DELETE FROM org.org_departments WHERE company_id = ? AND id = ?', [$companyId, $d3->id]);
            });
            $inv = $dbaPdo->query("SELECT company_id, department_id FROM org.org_invitations WHERE id = '{$invId}'")->fetch(PDO::FETCH_ASSOC);
            self::assertSame($companyId, $inv['company_id']);
            self::assertNull($inv['department_id']);
        });
    }

    /** @param Closure(Connection, PDO, Connection): void $test */
    private function withOrgDatabase(Closure $test): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $runId = $guard->runId();
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $maintDb = self::env('TEST_PGMAINTENANCE_DB');
        $dbaUser = self::env('TEST_PGUSERNAME');
        $dbaPass = getenv('TEST_PGPASSWORD') ?: '';
        $guard->assertEnvironmentAndHost($host);

        $catalog = (new PostgresAdmin($host, $port, $maintDb, $dbaUser, $dbaPass))->catalog();
        $provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
        $dbName = "flexcrm_test_{$runId}_p26_m2m";

        $connect = static function () use ($host, $port, $dbName, $dbaUser, $dbaPass): PDO {
            $pdo = new PDO(
                "pgsql:host={$host};port={$port};dbname={$dbName};connect_timeout=5",
                $dbaUser,
                $dbaPass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_PERSISTENT => false, Pgsql::ATTR_DISABLE_PREPARES => true],
            );
            PostgresIdentity::verify($pdo, $dbName, $dbaUser);

            return $pdo;
        };

        $provisioner->create($dbName, 'template0');
        $app = null;
        try {
            $dbaPdo = $connect();
            $passwords = [];
            foreach (ClusterRoleBootstrapper::loginRoleNames() as $loginRole) {
                $passwords[$loginRole] = self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($loginRole));
            }
            (new ClusterRoleBootstrapper())->bootstrapClusterRoles($dbaPdo, $passwords);
            $dbaPdo->exec("GRANT CONNECT ON DATABASE \"{$dbName}\" TO crm_core_migrator, crm_core_runtime, crm_core_worker, crm_core_maintenance");
            $dbaPdo->exec("GRANT org_tree_reader TO \"{$dbaUser}\" WITH ADMIN OPTION");

            $cell = dirname(__DIR__, 3);
            $app = require $cell.'/bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $config = $app->make('config');
            $baseConn = [
                'driver' => 'pgsql', 'url' => null, 'host' => $host, 'port' => $port, 'database' => $dbName,
                'charset' => 'utf8', 'prefix' => '', 'prefix_indexes' => true, 'sslmode' => 'prefer',
                'search_path' => 'org,access,integration,ext,pg_temp',
                'options' => [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false],
            ];
            $config->set('database.connections.tenant_bootstrap_admin', array_replace($baseConn, ['username' => $dbaUser, 'password' => $dbaPass]));
            $config->set('database.connections.tenant_direct', array_replace($baseConn, ['username' => 'crm_core_migrator', 'password' => $passwords['crm_core_migrator']]));
            $config->set('database.connections.pgsql', array_replace($baseConn, ['username' => 'crm_core_worker', 'password' => $passwords['crm_core_worker']]));

            $migrator = $app->make('migrator');
            $migrator->setConnection('tenant_direct');
            $migrator->getRepository()->createRepository();
            $migrator->run([$cell.'/database/migrations/2026_01_01_000002_create_tenant_org_and_rls_helpers.php']);

            $installer = require dirname(__DIR__, 5).'/packages/outbox/database/migrations/integration_schema_installer.php';
            $adminConn = $app->make('db')->connection('tenant_bootstrap_admin');
            $adminConn->transaction(static function (Connection $tx) use ($installer): void {
                $tx->unprepared('SET LOCAL ROLE crm_core_owner');
                $installer->install($tx, ownerRole: 'crm_core_owner',
                    roleToCellMap: ['crm_core_runtime' => 'crm-core', 'crm_core_worker' => 'crm-core'],
                    executeRoles: ['crm_core_runtime', 'crm_core_worker'], workerRoles: ['crm_core_worker']);
            });

            $test($app->make('db')->connection('pgsql'), $dbaPdo, $adminConn);
        } finally {
            if ($app instanceof Application) {
                foreach (['pgsql', 'tenant_direct', 'tenant_bootstrap_admin'] as $c) {
                    $app->make('db')->purge($c);
                }
            }
            $provisioner->drop($dbName, $dbName);
        }
    }

    private static function env(string $name): string
    {
        $val = getenv($name);
        if (!is_string($val) || $val === '') {
            throw new RuntimeException("Required test environment variable missing: {$name}");
        }

        return $val;
    }
}
