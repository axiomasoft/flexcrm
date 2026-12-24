<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Application\Queries\ListDepartmentsInput;
use FlexCrm\Modules\Organization\Application\Queries\ListDepartmentsQuery;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgDepartmentRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\Connection;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ListDepartmentsQueryTest extends TestCase
{
    private const string COMPANY_ID = '0190f1b2-3c4d-7e5f-8a6b-1c2d3e4f5a6b';

    private const string ACTOR_ID = '0190f1b2-3c4d-7e5f-9a6b-1c2d3e4f5a6c';

    private const string OPERATION_ID = '0190f1b2-3c4d-7e5f-aa6b-1c2d3e4f5a6d';

    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    public function test_list_passes_the_clamped_limit_into_the_subtree_read(): void
    {
        $departments = new RecordingDepartmentRepository(available: 120);
        $query = new ListDepartmentsQuery($departments);

        $page = $query->execute(new ListDepartmentsInput(limit: 500), $this->context());

        self::assertSame([100], $departments->limits);
        self::assertCount(100, $page->departments);
        self::assertSame(100, $page->totalCount);
        self::assertSame('0190f1b2-3c4d-7000-8000-000000000001', $page->departments[0]->departmentId);
    }

    public function test_list_clamps_a_non_positive_limit_to_one_node(): void
    {
        $departments = new RecordingDepartmentRepository(available: 40);
        $query = new ListDepartmentsQuery($departments);

        $page = $query->execute(new ListDepartmentsInput(limit: 0), $this->context());

        self::assertSame([1], $departments->limits);
        self::assertCount(1, $page->departments);
    }

    public function test_shipped_repository_limits_the_subtree_statement_and_leaves_moves_unbounded(): void
    {
        $limitedSql = null;
        $limitedParams = null;
        $openSql = null;
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))
            ->method('select')
            ->willReturnCallback(function (string $sql, array $params) use (&$limitedSql, &$limitedParams, &$openSql): array {
                if ($limitedSql === null) {
                    $limitedSql = $sql;
                    $limitedParams = $params;
                } else {
                    $openSql = $sql;
                }

                return [];
            });

        $repository = new PgDepartmentRepository(new PgConnectionResolver($connection));
        self::assertSame([], $repository->findSubtree(self::COMPANY_ID, 'd_root', 25));
        self::assertSame([], $repository->findSubtree(self::COMPANY_ID, 'd_root'));

        self::assertIsString($limitedSql);
        self::assertStringContainsString('path OPERATOR(ext.<@) ?::ext.ltree', $limitedSql);
        self::assertStringContainsString('ORDER BY ext.nlevel(path) ASC, id ASC', $limitedSql);
        self::assertStringContainsString('LIMIT ?', $limitedSql);
        self::assertSame([self::COMPANY_ID, 'd_root', 25], $limitedParams);
        self::assertIsString($openSql);
        self::assertStringNotContainsString('LIMIT', $openSql);
    }

    public function test_repository_rejects_a_non_positive_subtree_limit(): void
    {
        $repository = new PgDepartmentRepository(new PgConnectionResolver($this->createMock(Connection::class)));

        $this->expectException(DomainProblem::class);
        $repository->findSubtree(self::COMPANY_ID, 'd_root', 0);
    }

    private function context(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::COMPANY_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'scoped',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: 'd_root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(self::OPERATION_ID),
            idempotencyKey: null,
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 2_000_000_000,
            channel: 'rest',
        );
    }
}

final class RecordingDepartmentRepository implements DepartmentRepository
{
    /** @var list<?int> */
    public array $limits = [];

    public function __construct(private readonly int $available) {}

    public function findById(string $companyId, string $departmentId): ?DepartmentNode
    {
        return null;
    }

    public function findSubtree(string $companyId, string $rootPath, ?int $limit = null): array
    {
        $this->limits[] = $limit;
        $count = $limit ?? $this->available;
        $nodes = [];
        for ($i = 1; $i <= $count; $i++) {
            $nodes[] = new DepartmentNode(
                id: sprintf('0190f1b2-3c4d-7000-8000-%012d', $i),
                companyId: $companyId,
                parentId: null,
                label: 'd_node',
                path: $rootPath,
                name: 'Node '.$i,
                code: null,
                headUserId: null,
                sortOrder: $i,
            );
        }

        return $nodes;
    }

    public function insert(DepartmentNode $department): void
    {
        throw new LogicException('not used');
    }

    public function updatePaths(string $companyId, string $movedDepartmentId, ?string $newParentId, array $pathRewrites): int
    {
        throw new LogicException('not used');
    }

    public function softDelete(string $companyId, string $departmentId): bool
    {
        throw new LogicException('not used');
    }

    public function currentOrgEpoch(): int
    {
        throw new LogicException('not used');
    }
}
