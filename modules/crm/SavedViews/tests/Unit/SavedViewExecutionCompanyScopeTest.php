<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Tests\Unit;

use DateTimeImmutable;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\SavedViews\Application\Services\SavedViewExecutionService;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Services\ViewAstFlsSanitizer;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewType;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemorySavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Infrastructure\Sql\PgFilterAstCompiler;
use FlexCMS\Sdk\Access\FieldAccessMode;
use FlexCMS\Sdk\Entity\EntityTypeKey;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

final class SavedViewExecutionCompanyScopeTest extends TestCase
{
    private const string COMPANY_ID = '0194f3a0-1111-7000-8000-000000000011';

    private const string ACTOR_ID = '0194f3a0-9001-7000-8000-000000000091';

    private const string VIEW_ID = '0194f3a0-7777-7000-8000-000000000001';

    public function test_execute_binds_the_view_company_before_limit(): void
    {
        $entityType = EntityTypeKey::fromString('sales.deal');
        $catalog = new InMemoryEntityFieldCatalog();
        $catalog->registerEntity($entityType, 'sales.deals', [
            new EntityFieldDefinition('title', 'title', 'text'),
        ]);

        $executor = new class implements SavedViewEntityExecutor {
            public string $sql = '';

            /** @var list<string|int|bool|null> */
            public array $bindings = [];

            public function supports(EntityTypeKey $entityType): bool
            {
                return true;
            }

            public function execute(
                EntityTypeKey $entityType,
                CompiledFilterQuery $compiledQuery,
                CursorPage $page,
                OperationContext $ctx,
            ): array {
                $this->sql = $compiledQuery->sql;
                $this->bindings = $compiledQuery->bindings;

                return ['rows' => [], 'next_cursor' => null];
            }
        };

        $now = new DateTimeImmutable('2026-06-15T00:00:00Z');
        $record = (new SavedView(
            id: self::VIEW_ID,
            companyId: self::COMPANY_ID,
            entityType: $entityType,
            ownerUserId: self::ACTOR_ID,
            title: 'Pipeline',
            viewType: ViewType::List,
            visibility: ViewVisibility::Private,
            creatorTimezone: 'UTC',
            filterAst: [
                'combinator' => 'and',
                'items' => [['field' => 'title', 'op' => 'eq', 'value' => 'Enterprise']],
            ],
            sortSpec: [],
            displayFields: ['title'],
            version: 1,
            createdAt: $now,
            updatedAt: $now,
        ))->toRecord();

        $views = new class($record) implements SavedViewRepository {
            /** @param array<string, mixed> $record */
            public function __construct(private array $record) {}

            public function findById(string $viewId): ?array
            {
                return $this->record['id'] === $viewId ? $this->record : null;
            }

            public function listVisible(?EntityTypeKey $entityType = null, ?string $afterId = null, int $limit = 50): array
            {
                return [];
            }

            public function insert(array $view): array
            {
                return $view;
            }

            public function updateWithOcc(array $view, int $expectedVersion): array
            {
                return $view;
            }

            public function delete(string $viewId): bool
            {
                return false;
            }
        };

        $shares = new class implements SavedViewShareRepository {
            public function findByViewId(string $savedViewId): array
            {
                return [];
            }

            public function replaceShares(string $savedViewId, string $companyId, array $shares): array
            {
                return [];
            }
        };

        $policies = new class implements FieldPolicyResolver {
            public function resolveModes(EntityTypeKey $entityType, array $fields, OperationContext $ctx): array
            {
                $modes = [];
                foreach ($fields as $field) {
                    $modes[$field] = FieldAccessMode::READ_ONLY;
                }

                return $modes;
            }
        };

        $ctx = $this->context();
        $access = $this->createMock(AccessPipeline::class);
        $access->expects(self::once())->method('prepare')->with('crm.deal.view')->willReturn(
            new PreparedAuthorization(new \stdClass(), $ctx->accountId->value, self::COMPANY_ID, self::ACTOR_ID,
                'user', self::ACTOR_ID, $ctx->activeRoleId->value, 'employee', 'session', 'assignment',
                1, 1, 1, 1, 1, 1, 'crm.deal.view', ResolvedFieldPolicy::fromRules([]),
                dataScope: 'company', companyScopeIds: [self::COMPANY_ID]),
        );
        $access->expects(self::once())->method('execute')->willReturnCallback(static fn ($grant, $work) => $work());
        $service = new SavedViewExecutionService(
            $views,
            $shares,
            $policies,
            new ViewAstFlsSanitizer(),
            new PgFilterAstCompiler($catalog),
            new InMemorySavedViewExecutorRegistry([$executor]),
            access: $access,
        );

        $result = $service->executeSavedView(self::VIEW_ID, new CursorPage(limit: 10), $ctx);
        self::assertSame([], $result['rows']);

        self::assertStringContainsString('FROM "sales"."deals" r', $executor->sql);
        self::assertStringContainsString('r."company_id" = $3::uuid', $executor->sql);
        self::assertStringContainsString('LIMIT $2', $executor->sql);
        self::assertSame([
            'Enterprise',
            10,
            self::COMPANY_ID,
        ], $executor->bindings);
    }

    private function context(): OperationContext
    {
        return new OperationContext(
            appId: 'crm',
            accountId: UuidV7::fromString('0194f3a0-0101-7000-8000-000000000001'),
            activeScopeId: UuidV7::fromString(self::COMPANY_ID),
            scopeMode: 'scoped',
            visibleScopeIds: [self::COMPANY_ID],
            actorId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: UuidV7::fromString('0194f3a0-8001-7000-8000-000000000081'),
            scopePath: 'hq.sales',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-0105-7000-8000-000000000005'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadline: hrtime(true) + 5_000_000_000,
            channel: 'mcp',
        );
    }
}
