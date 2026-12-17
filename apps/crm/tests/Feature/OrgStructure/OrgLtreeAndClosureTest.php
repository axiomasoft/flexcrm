<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Kernel\Problem\DomainProblem;
use Closure;
use LogicException;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Hierarchy\LtreePathCodec;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Organization\Application\CompanyTreeService;
use FlexCrm\Modules\Organization\Application\DepartmentTreeService;
use FlexCrm\Modules\Organization\Application\OrgUserSyncService;
use FlexCrm\Modules\Organization\Application\Ports\CompanyRepository;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\OrgUserRepository;
use FlexCrm\Modules\Organization\Application\Ports\ProfileLookup;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\CompanyNode;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\RussianCompanyRequisites;
use FlexCrm\Modules\Organization\Domain\TreeMovePlanner;
use FlexCrm\Modules\Organization\Infrastructure\Consumers\OrgUserSyncConsumer;
use FlexCrm\Modules\Organization\Infrastructure\Outbox\OutboxOrgEventPublisher;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgCompanyRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgDepartmentMemberRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgDepartmentRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgOrgUserRepository;
use FlexCrm\Modules\Organization\Infrastructure\UuidV7Generator;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 5).'/packages/runtime/src/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $roots = [
        'FlexCrm\Modules\Organization\\' => dirname(__DIR__, 5).'/modules/crm/Organization/src/',
        'FlexCrm\\Modules\\Provisioning\\' => dirname(__DIR__, 5).'/modules/central/Provisioning/src/',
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

final class OrgLtreeAndClosureTest extends TestCase
{
    #[Group('unit')]
    public function test_tree_move_planner_rewrites_descendants_and_rejects_cycles(): void
    {
        $planner = new TreeMovePlanner();
        $rootId = '0194f3a0-0001-7000-8000-000000000001';
        $alphaId = '0194f3a0-0002-7000-8000-000000000002';
        $betaId = '0194f3a0-0003-7000-8000-000000000003';
        $childId = '0194f3a0-0004-7000-8000-000000000004';

        $rLabel = OrgIdentifier::departmentLabel($rootId);
        $aLabel = OrgIdentifier::departmentLabel($alphaId);
        $bLabel = OrgIdentifier::departmentLabel($betaId);
        $cLabel = OrgIdentifier::departmentLabel($childId);

        $rPath = $rLabel;
        $aPath = $rLabel.'.'.$aLabel;
        $bPath = $rLabel.'.'.$bLabel;
        $cPath = $aPath.'.'.$cLabel;

        $plan = $planner->planMove($alphaId, $aPath, $betaId, $bPath, [
            ['id' => $alphaId, 'path' => $aPath],
            ['id' => $childId, 'path' => $cPath],
        ]);

        self::assertSame($bPath.'.'.$aLabel, $plan['newRootPath']);
        self::assertSame($bPath.'.'.$aLabel, $plan['rewrites'][$alphaId]);
        self::assertSame($bPath.'.'.$aLabel.'.'.$cLabel, $plan['rewrites'][$childId]);
        self::assertTrue(LtreePathCodec::isAncestorOf($rPath, $plan['rewrites'][$childId]));

        $this->expectException(DomainProblem::class);
        $planner->planMove($alphaId, $aPath, $childId, $cPath, [
            ['id' => $alphaId, 'path' => $aPath],
            ['id' => $childId, 'path' => $cPath],
        ]);
    }

    #[Group('unit')]
    public function test_russian_company_requisites_validate_format_without_uniqueness(): void
    {
        $first = new RussianCompanyRequisites('7707083893', '770701001', '1027700132195');
        $second = new RussianCompanyRequisites('7707083893', '7707AB001', '1027700132195');

        self::assertSame($first->inn, $second->inn);
        self::assertSame('7707AB001', $second->kpp);

        $this->expectException(DomainProblem::class);
        new RussianCompanyRequisites('12345', null, null);
    }

    #[Group('unit')]
    public function test_company_and_department_services_fail_with_409_on_advisory_lock_contention(): void
    {
        $contendedTx = $this->createStub(OrgTransaction::class);
        $contendedTx->method('run')->willReturnCallback(static fn (callable $fn) => $fn());
        $contendedTx->method('acquireAdvisoryXactLock')->willReturn(false);

        $outbox = new class implements OrgOutbox {
            public function publish(OrgActorContext $context, DomainEvent $event, int $orderingSeq, int $revision, ?string $scopeId = null, array $consumers = []): void {}
        };
        $uuids = new UuidV7Generator();
        $context = new OrgActorContext(
            accountId: '0194f3a0-0001-7000-8000-000000000010',
            companyId: '0194f3a0-0001-7000-8000-000000000011',
            companyMode: 'holding_all',
            actorId: '0194f3a0-0001-7000-8000-000000000012',
            activeRoleId: '0194f3a0-0001-7000-8000-000000000013',
        );

        $companySvc = new CompanyTreeService(
            $contendedTx,
            $this->createStub(CompanyRepository::class),
            $outbox,
            $uuids,
        );

        try {
            $companySvc->moveSubtree($context, '0194f3a0-0001-7000-8000-000000000011', null);
            self::fail('Expected DomainProblem on contended company lock.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('org.concurrency_conflict', $e->errorCode);
        }

        $deptSvc = new DepartmentTreeService(
            $contendedTx,
            $this->createStub(DepartmentRepository::class),
            $this->createStub(DepartmentMemberRepository::class),
            $outbox,
            $uuids,
        );

        try {
            $deptSvc->moveSubtree(
                $context,
                '0194f3a0-0001-7000-8000-000000000011',
                '0194f3a0-0001-7000-8000-000000000014',
                null,
            );
            self::fail('Expected DomainProblem on contended department lock.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('org.concurrency_conflict', $e->errorCode);
        }
    }

    #[Group('unit')]
    public function test_org_user_sync_fetches_outside_transaction_and_enforces_lww_guard(): void
    {
        $events = [];
        $tx = new class($events) implements OrgTransaction {
            public int $inTx = 0;

            /** @param list<string> $events */
            public function __construct(public array &$events) {}

            public function run(callable $fn): mixed
            {
                $this->inTx++;
                $this->events[] = 'tx:enter';
                try {
                    return $fn();
                } finally {
                    $this->events[] = 'tx:exit';
                    $this->inTx--;
                }
            }

            public function isActive(): bool
            {
                return $this->inTx > 0;
            }

            public function afterCommit(callable $fn): void
            {
                throw new LogicException('Unexpected after-commit callback.');
            }

            public function scope(): ScopeContext
            {
                throw new LogicException('Unexpected scope access.');
            }

            public function acquireAdvisoryXactLock(string $lockKey): bool
            {
                return true;
            }
        };

        $lookup = new class($tx) implements ProfileLookup {
            public function __construct(private object $tx) {}

            public function fetchProfile(string $identityId, int $minimumVersion, string $eventAccountId): array
            {
                TestCase::assertSame(0, $this->tx->inTx, 'External profile lookup must run outside DB transaction.');
                $this->tx->events[] = 'lookup:external';

                return [
                    'version' => $minimumVersion === 5 ? 6 : $minimumVersion,
                    'attributes' => [
                        'email' => 'synced@example.test', 'phone' => null, 'full_name' => 'Synced Name',
                        'locale' => 'en', 'timezone' => 'UTC',
                    ],
                ];
            }
        };

        $userRepo = new class implements OrgUserRepository {
            public int $storedVersion = 2;

            public string $storedName = 'Initial';

            public function syncProfileLww(string $userId, int $profileVersion, array $attributes): bool
            {
                if ($this->storedVersion >= $profileVersion) {
                    return false;
                }
                $this->storedVersion = $profileVersion;
                $this->storedName = $attributes['full_name'] ?? $this->storedName;

                return true;
            }
        };

        $service = new OrgUserSyncService($tx, $userRepo, $lookup);
        $consumer = new OrgUserSyncConsumer($service);
        $identityId = '0194f3a0-0001-7000-8000-000000000099';

        $staleEnvelope = new \FlexChassis\Kernel\Events\EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'identity.profile.synced',
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            producerCell: 'central',
            routingScope: 'cross_plane',
            accountId: '0194f3a0-0001-7000-8000-000000000000',
            scopeId: null,
            originScopeType: 'control_plane',
            originScopeId: $identityId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'identity:'.$identityId,
            orderingSeq: 1,
            revision: 1,
            payloadSha256: 'jcs-sha256-v1:'.str_repeat('a', 64),
            traceparent: null,
            causationId: null,
            correlationId: null,
            payload: ['identity_id' => $identityId, 'profile_version' => 2],
        );
        $consumer->handle(new ConsumedDelivery('d1', '2026-01-01', $staleEnvelope->eventId, '2026-01-01', 'l1', 1, 1, 0, $staleEnvelope));
        self::assertSame('Initial', $userRepo->storedName);

        $newerEnvelope = new \FlexChassis\Kernel\Events\EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'identity.profile.synced',
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            producerCell: 'central',
            routingScope: 'cross_plane',
            accountId: '0194f3a0-0001-7000-8000-000000000000',
            scopeId: null,
            originScopeType: 'control_plane',
            originScopeId: $identityId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'identity:'.$identityId,
            orderingSeq: 2,
            revision: 2,
            payloadSha256: 'jcs-sha256-v1:'.str_repeat('b', 64),
            traceparent: null,
            causationId: null,
            correlationId: null,
            payload: ['identity_id' => $identityId, 'profile_version' => 5],
        );
        $consumer->handle(new ConsumedDelivery('d2', '2026-01-01', $newerEnvelope->eventId, '2026-01-01', 'l2', 2, 1, 0, $newerEnvelope));
        self::assertSame(6, $userRepo->storedVersion);
        self::assertSame('Synced Name', $userRepo->storedName);
        self::assertSame(['lookup:external', 'tx:enter', 'tx:exit'], array_slice($tx->events, -3));
    }

    #[Group('pg-integration')]
    public function test_holding_3_companies_duplicate_inn_8_depts_closure_move_cycle_and_lock_contention(): void
    {
        $this->withOrgDatabase(function (Connection $db, PDO $dbaPdo, Closure $connectRole, Connection $maintenance): void {
            $accountId = UuidV7::generate();
            $actorId = UuidV7::generate();
            $roleId = UuidV7::generate();

            $resolver = new PgConnectionResolver($db);
            $tx = new PgOrgTransactionManager($resolver, $db->transaction(...), new TenantSqlGuard());
            $companyRepo = new PgCompanyRepository($resolver);
            $deptRepo = new PgDepartmentRepository($resolver);
            $memberRepo = new PgDepartmentMemberRepository($resolver);
            $outbox = new OutboxOrgEventPublisher($resolver);
            $uuids = new UuidV7Generator();

            $companySvc = new CompanyTreeService($tx, $companyRepo, $outbox, $uuids);
            $deptSvc = new DepartmentTreeService($tx, $deptRepo, $memberRepo, $outbox, $uuids);

            // Seed holding_root + actor user + membership under system mode first so RLS permits holding_all
            $rootId = UuidV7::generate();
            $rootLabel = OrgIdentifier::companyLabel($rootId);

            $maintenance->transaction(function () use ($maintenance, $accountId, $actorId, $rootId, $rootLabel): void {
                $maintenance->unprepared('SET LOCAL ROLE crm_core_maintenance');
                $this->setTxGucs($maintenance, $accountId, $rootId, 'system', [], $actorId);
                $maintenance->insert(
                    "INSERT INTO org.org_users (id, email, phone, full_name, is_company_owner) VALUES (?, 'owner@acme.ru', '+79990000001', 'Owner User', true)",
                    [$actorId],
                );
                $maintenance->insert(
                    "INSERT INTO org.org_companies (id, parent_company_id, label, path, kind, name, inn, kpp, ogrn, is_holding_root, is_primary)
                     VALUES (?, NULL, ?, ?::ext.ltree, 'holding_root', 'Holding Root', '7707083893', '770701001', '1027700132195', true, true)",
                    [$rootId, $rootLabel, $rootLabel],
                );
                $maintenance->insert(
                    'INSERT INTO org.org_company_members (company_id, user_id, is_default) VALUES (?, ?, true)',
                    [$rootId, $actorId],
                );
            });

            $ctx = new OrgActorContext($accountId, $rootId, 'holding_all', $actorId, $roleId);

            // Create GC Alpha & Subcontractor Beta with duplicate INN/KPP/OGRN (proves H3 non-uniqueness)
            $gcAlpha = $this->inRuntimeTx(
                $db, $accountId, $rootId, 'holding_all', $actorId, $roleId,
                fn () => $companySvc->createCompany(
                    $ctx, 'GC Alpha', 'legal_entity', $rootId,
                    inn: '7707083893', kpp: '770701001', ogrn: '1027700132195',
                ),
            );
            $subBeta = $this->inRuntimeTx(
                $db, $accountId, $rootId, 'holding_all', $actorId, $roleId,
                fn () => $companySvc->createCompany(
                    $ctx, 'Subcontractor Beta', 'branch', $gcAlpha->id,
                    inn: '7707083893', kpp: '770701001', ogrn: '1027700132195',
                ),
            );

            self::assertSame($rootLabel.'.'.$gcAlpha->label, $gcAlpha->path);
            self::assertSame($gcAlpha->path.'.'.$subBeta->label, $subBeta->path);

            $maintenance->transaction(function () use ($maintenance, $accountId, $actorId, $gcAlpha): void {
                $maintenance->unprepared('SET LOCAL ROLE crm_core_maintenance');
                $this->setTxGucs($maintenance, $accountId, $gcAlpha->id, 'system', [], $actorId);
                $maintenance->insert(
                    'INSERT INTO org.org_company_members (company_id, user_id) VALUES (?, ?)',
                    [$gcAlpha->id, $actorId],
                );
            });

            $readEpoch = fn (): int => $this->inRuntimeTx(
                $db, $accountId, $rootId, 'holding_all', $actorId, $roleId, $companyRepo->currentOrgEpoch(...),
            );
            $oldEpoch = $readEpoch();
            foreach (['scoped', 'holding_subtree'] as $mode) {
                $limited = new OrgActorContext($accountId, $gcAlpha->id, $mode, $actorId, $roleId);
                try {
                    $this->inRuntimeTx(
                        $db, $accountId, $gcAlpha->id, $mode, $actorId, $roleId,
                        fn () => $companySvc->moveSubtree($limited, $gcAlpha->id, null),
                    );
                    self::fail('Expected the incomplete company subtree rewrite to roll back.');
                } catch (QueryException $error) {
                    self::assertSame('42501', (string) $error->getCode());
                }
                self::assertSame($oldEpoch, $readEpoch());
                $checkPath = $dbaPdo->prepare('SELECT path::text FROM org.org_companies WHERE id = ?');
                $checkPath->execute([$gcAlpha->id]);
                self::assertSame($gcAlpha->path, $checkPath->fetchColumn());
                $checkPath->execute([$subBeta->id]);
                self::assertSame($subBeta->path, $checkPath->fetchColumn());
            }
            $companyMove = $this->inRuntimeTx(
                $db, $accountId, $rootId, 'holding_all', $actorId, $roleId,
                fn () => $companySvc->moveSubtree($ctx, $gcAlpha->id, null),
            );
            self::assertSame(2, $companyMove->rewrittenCount);
            self::assertSame($gcAlpha->label, $companyMove->newPath);

            // Build 8 departments across 3 levels inside GC Alpha:
            // L1: d1, d2
            // L2: d1_1 -> d1, d1_2 -> d1, d2_1 -> d2
            // L3: d1_1_1 -> d1_1, d1_1_2 -> d1_1, d1_2_1 -> d1_2
            $depts = $this->inRuntimeTx($db, $accountId, $gcAlpha->id, 'holding_all', $actorId, $roleId, function () use ($deptSvc, $ctx, $gcAlpha): array {
                $d1 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Ops');
                $d2 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Finance');
                $d11 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Ops North', $d1->id);
                $d12 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Ops South', $d1->id);
                $d21 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Treasury', $d2->id);
                $d111 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Site A', $d11->id);
                $d112 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Site B', $d11->id);
                $d121 = $deptSvc->createDepartment($ctx, $gcAlpha->id, 'Site C', $d12->id);

                return compact('d1', 'd2', 'd11', 'd12', 'd21', 'd111', 'd112', 'd121');
            });

            $epochBeforeMove = $readEpoch();

            // Move d11 (with children d111, d112) under d2 -> verifies ltree path rewrite, closure rows, and org_epoch++
            $moveResult = $this->inRuntimeTx($db, $accountId, $gcAlpha->id, 'holding_all', $actorId, $roleId, function () use ($deptSvc, $ctx, $gcAlpha, $depts): \FlexCrm\Modules\Organization\Contracts\Data\TreeMoveResult {
                return $deptSvc->moveSubtree($ctx, $gcAlpha->id, $depts['d11']->id, $depts['d2']->id);
            });

            self::assertSame(3, $moveResult->rewrittenCount);
            self::assertGreaterThan($epochBeforeMove, $moveResult->orgEpoch);
            self::assertSame($depts['d2']->path.'.'.$depts['d11']->label, $moveResult->newPath);

            // Verify org_dept_closure rows reflect d2 -> d11 (depth 1) and d2 -> d111 (depth 2), and NOT d1 -> d11
            $this->inRuntimeTx($db, $accountId, $gcAlpha->id, 'holding_all', $actorId, $roleId, function () use ($db, $gcAlpha, $depts): void {
                $d2ToD111 = $db->selectOne(
                    'SELECT depth FROM org.org_dept_closure WHERE company_id = ? AND ancestor_id = ? AND descendant_id = ?',
                    [$gcAlpha->id, $depts['d2']->id, $depts['d111']->id],
                    false,
                );
                self::assertNotNull($d2ToD111);
                self::assertSame(2, (int) $d2ToD111->depth);

                $oldAnc = $db->selectOne(
                    'SELECT 1 FROM org.org_dept_closure WHERE company_id = ? AND ancestor_id = ? AND descendant_id = ?',
                    [$gcAlpha->id, $depts['d1']->id, $depts['d111']->id],
                    false,
                );
                self::assertNull($oldAnc);
            });

            $this->inRuntimeTx($db, $accountId, $gcAlpha->id, 'holding_all', $actorId, $roleId, function () use ($db, $gcAlpha): void {
                $row = $db->selectOne(<<<'SQL'
                    WITH RECURSIVE chain AS (
                        SELECT uuidv7() AS id, NULL::uuid AS parent_id, 'd_deep'::ext.ltree AS path, 0 AS depth
                        UNION ALL
                        SELECT uuidv7(), id, path || 'd_deep'::ext.ltree, depth + 1
                          FROM chain WHERE depth < 65
                    ), inserted AS (
                        INSERT INTO org.org_departments (id, company_id, parent_id, label, path, name)
                        SELECT id, ?, parent_id, 'd_' || replace(id::text, '-', ''), path, 'Deep department'
                          FROM chain
                        RETURNING id
                    )
                    SELECT count(*) AS count FROM inserted
                    SQL, [$gcAlpha->id], false);
                self::assertSame(66, (int) $row->count);
                $row = $db->selectOne('SELECT max(depth) AS depth FROM org.org_dept_closure WHERE company_id = ?', [$gcAlpha->id], false);
                self::assertSame(65, (int) $row->depth);
            });

            // Moving parent d2 under its descendant d111 fails with 422 cycle_detected
            try {
                $this->inRuntimeTx($db, $accountId, $gcAlpha->id, 'holding_all', $actorId, $roleId, function () use ($deptSvc, $ctx, $gcAlpha, $depts): void {
                    $deptSvc->moveSubtree($ctx, $gcAlpha->id, $depts['d2']->id, $depts['d111']->id);
                });
                self::fail('Expected cycle_detected when moving department under its descendant.');
            } catch (DomainProblem $e) {
                self::assertSame(422, $e->httpStatus());
                self::assertSame('org.hierarchy_cycle', $e->errorCode);
            }

            // Parallel move lock contention: another backend holds the dept advisory xact lock
            $holderPdo = $connectRole('crm_core_runtime');
            $holderPdo->beginTransaction();
            try {
                $lockStmt = $holderPdo->prepare('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))');
                $lockStmt->execute(['flexcrm:org_tree:departments:'.$gcAlpha->id]);
                self::assertTrue((bool) $lockStmt->fetchColumn());

                try {
                    $this->inRuntimeTx($db, $accountId, $gcAlpha->id, 'holding_all', $actorId, $roleId, function () use ($deptSvc, $ctx, $gcAlpha, $depts): void {
                        $deptSvc->moveSubtree($ctx, $gcAlpha->id, $depts['d1']->id, $depts['d21']->id);
                    });
                    self::fail('Expected 409 command_in_progress under parallel lock contention.');
                } catch (DomainProblem $e) {
                    self::assertSame(409, $e->httpStatus());
                    self::assertSame('org.concurrency_conflict', $e->errorCode);
                }
            } finally {
                if ($holderPdo->inTransaction()) {
                    $holderPdo->rollBack();
                }
                unset($holderPdo);
            }

            // Verify Outbox recorded org.company.* and org.department.* events
            $outboxCount = (int) $dbaPdo->query("SELECT count(*) FROM integration.events WHERE event_type LIKE 'org.%'")->fetchColumn();
            self::assertGreaterThanOrEqual(11, $outboxCount);

            // Verify OrgUserSyncConsumer LWW guard on live org.org_users
            $userRepo = new PgOrgUserRepository($resolver);
            $syncSvc = new OrgUserSyncService($tx, $userRepo);
            $this->inRuntimeTx($db, $accountId, $rootId, 'holding_all', $actorId, $roleId, function () use ($syncSvc, $actorId): void {
                self::assertTrue($syncSvc->syncProfile($actorId, 3, ['full_name' => 'Updated v3']));
                self::assertFalse($syncSvc->syncProfile($actorId, 2, ['full_name' => 'Stale v2']));
            });
            $actualName = (string) $dbaPdo->query("SELECT full_name FROM org.org_users WHERE id = '{$actorId}'")->fetchColumn();
            self::assertSame('Updated v3', $actualName);
        });
    }

    private function inRuntimeTx(
        Connection $db,
        string $accountId,
        string $companyId,
        string $mode,
        string $actorId,
        string $roleId,
        Closure $fn,
    ): mixed {
        return $db->transaction(function () use ($db, $accountId, $companyId, $mode, $actorId, $roleId, $fn): mixed {
            $this->setTxGucs($db, $accountId, $companyId, $mode, null, $actorId, $roleId);

            return $fn();
        });
    }

    /** @param list<string>|null $explicitVisible */
    private function setTxGucs(
        Connection $db,
        string $accountId,
        string $companyId,
        string $mode,
        ?array $explicitVisible,
        string $actorId,
        ?string $roleId = null,
    ): void {
        $db->selectOne(
            <<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_mode', ?, true),
                   pg_catalog.set_config('flexcrm.actor_id', ?, true),
                   pg_catalog.set_config('flexcrm.active_role_id', ?, true),
                   pg_catalog.set_config('flexcrm.active_role_slug', 'owner', true)
            SQL,
            [$accountId, $companyId, $mode, $actorId, $roleId ?? $actorId],
            false,
        );

        if ($explicitVisible === null) {
            $db->selectOne(
                "SELECT pg_catalog.set_config('flexcrm.visible_company_ids', COALESCE(org.resolve_visible_companies(?, ?, ?)::text, '{}'), true)",
                [$actorId, $companyId, $mode],
                false,
            );
        } else {
            $literal = $explicitVisible === [] ? '{}' : '{'.implode(',', $explicitVisible).'}';
            $db->selectOne("SELECT pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)", [$literal], false);
        }
    }

    /** @param Closure(Connection, PDO, Closure, Connection): void $test */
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
        $dbName = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$runId;

        $connect = static function (?string $role = null) use ($host, $port, $dbName, $dbaUser, $dbaPass): PDO {
            $user = $role ?? $dbaUser;
            $pass = $role === null ? $dbaPass : self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
            $pdo = new PDO(
                "pgsql:host={$host};port={$port};dbname={$dbName};connect_timeout=5",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_PERSISTENT => false, Pgsql::ATTR_DISABLE_PREPARES => true],
            );
            PostgresIdentity::verify($pdo, $dbName, $user);

            return $pdo;
        };

        $provisioner->create($dbName, 'flexcrm_test_'.$runId.'_tpl_v1');
        $app = null;
        try {
            $dbaPdo = $connect(null);
            $passwords = [];
            foreach (ClusterRoleBootstrapper::loginRoleNames() as $loginRole) {
                $passwords[$loginRole] = self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($loginRole));
            }
            $bootstrapper = new ClusterRoleBootstrapper();
            $bootstrapper->bootstrapClusterRoles($dbaPdo, $passwords);
            $dbaPdo->exec("GRANT CONNECT ON DATABASE \"{$dbName}\" TO crm_core_migrator, crm_core_runtime, crm_core_worker, crm_core_maintenance, cp_migrator");
            $dbaPdo->exec("GRANT org_tree_reader TO \"{$dbaUser}\" WITH ADMIN OPTION");

            $cell = dirname(__DIR__, 3);
            $app = require $cell.'/bootstrap/app.php';
            try {
                $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            } finally {
                restore_error_handler();
                restore_exception_handler();
            }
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

            self::assertSame(1, (int) $dbaPdo->query(
                "SELECT count(*) FROM meta.schema_migrations WHERE migration_id = 'crm:2026_01_01_000002_create_tenant_org_and_rls_helpers'",
            )->fetchColumn());

            $owners = $dbaPdo->query(<<<'SQL'
                SELECT p.oid::regprocedure::text AS signature, p.proowner::regrole::text
                  FROM pg_catalog.pg_proc p
                  JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                 WHERE n.nspname = 'org' AND p.prosecdef
                 ORDER BY p.oid::regprocedure::text COLLATE "C"
                SQL)->fetchAll(PDO::FETCH_KEY_PAIR);
            self::assertSame([
                'org.assert_invitation_issue_ready_v1(uuid,text)' => 'crm_core_owner',
                'org.exchange_quota_seats_v1(uuid,uuid)' => 'crm_core_owner',
                'org.finalize_invitation_seat_v1(uuid,uuid,uuid,text,text,text,text,bigint)' => 'crm_core_owner',
                'org.reconcile_seats_v1(numeric)' => 'crm_core_owner',
                'org.remove_company_member_v1(uuid,uuid,bigint,text,text)' => 'crm_core_owner',
                'org.remove_member_v1(uuid,uuid)' => 'crm_core_owner',
                'org.resolve_visible_companies(uuid,uuid,text)' => 'org_tree_reader',
                'org.resume_invitation_member_v1(uuid,uuid,uuid)' => 'crm_core_owner',
                'org.trg_org_departments_closure_insert_fn()' => 'org_tree_reader',
                'org.trg_org_departments_closure_reparent_fn()' => 'org_tree_reader',
                'org.trg_org_tree_bump_epoch()' => 'org_tree_reader',
            ], $owners);

            $adminConn = $app->make('db')->connection('tenant_bootstrap_admin');
            self::assertSame('feed_owner', $dbaPdo->query(
                "SELECT relowner::regrole::text FROM pg_catalog.pg_class WHERE oid = 'integration.events'::regclass",
            )->fetchColumn());

            $runtimeDb = $app->make('db')->connection('pgsql');
            $test($runtimeDb, $dbaPdo, $connect, $adminConn);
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
