<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Actions\DeleteSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\DeleteSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Actions\ShareSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\ShareSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Actions\UpdateSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\UpdateSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewQuery;
use FlexCrm\Modules\SavedViews\Application\Queries\GetSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Queries\GetSavedViewQuery;
use FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsInput;
use FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsQuery;
use FlexCrm\Modules\SavedViews\Application\Services\SavedViewExecutionService;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;
use FlexCrm\Modules\SavedViews\Domain\Services\ViewAstFlsSanitizer;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewType;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemorySavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Modules\SavedViews\Infrastructure\Sql\PgFilterAstCompiler;
use FlexCrm\Modules\SavedViews\Presentation\Http\SavedViewResponseProjector;
use FlexCrm\Sdk\Access\FieldAccessMode;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class SavedViewsRlsAndFlsIntegrationTest extends TestCase
{
    public function test_private_vs_shared_rls_policies(): void
    {
        // 1. Verify real PG 19 migration DDL & 4-policy InitPlan RLS generation
        $txDepth = 0;
        /** @var list<string> $statements */
        $statements = [];
        $recordingDb = $this->createRecordingConnection($txDepth, $statements, 'acc_0123456789abcdef0123456789abcdef');
        $migrationPath = dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_03_000002_create_views_schema.php';
        $migration = require $migrationPath;
        $rls = new RlsPolicyBuilder($recordingDb, 'views');
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $recordingDb, $rls);

        $joinedSql = implode("\n", $statements);
        foreach (['saved_views', 'saved_view_shares', 'saved_view_pins'] as $tbl) {
            self::assertStringContainsString(sprintf('ALTER TABLE "views"."%s" ENABLE ROW LEVEL SECURITY;', $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('ALTER TABLE "views"."%s" FORCE ROW LEVEL SECURITY;', $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_select" ON "views"."%s" AS PERMISSIVE FOR SELECT TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_insert" ON "views"."%s" AS PERMISSIVE FOR INSERT TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_update" ON "views"."%s" AS PERMISSIVE FOR UPDATE TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_delete" ON "views"."%s" AS PERMISSIVE FOR DELETE TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
        }
        self::assertStringNotContainsString('app.', $joinedSql);
        self::assertStringContainsString('OPERATOR(ext.@>)', $joinedSql);
        self::assertStringContainsString("pg_catalog.current_setting('flexcrm.visible_company_ids', true)", $joinedSql);
        self::assertStringContainsString('views.is_saved_view_owner', $joinedSql);
        self::assertStringContainsString('SECURITY DEFINER', $joinedSql);
        self::assertStringContainsString('SET search_path = pg_catalog', $joinedSql);
        self::assertStringContainsString("target_kind <> 'department' OR target_ref ~", $joinedSql);
        self::assertStringContainsString('saved_views_owner_select', $joinedSql);

        // 2. Verify private vs shared RLS visibility + FLS shared execution + _fls_masked_fields + 6 MCP tools
        $companyId = '0194f3a0-1111-7000-8000-000000000011';
        $adminId = '0194f3a0-9001-7000-8000-000000000091';
        $salesUserId = '0194f3a0-9002-7000-8000-000000000092';
        $outsiderUserId = '0194f3a0-9003-7000-8000-000000000093';
        $salesRoleId = '0194f3a0-8001-7000-8000-000000000081';
        $outsiderRoleId = '0194f3a0-8002-7000-8000-000000000082';

        $gucState = [
            'company_id' => $companyId,
            'visible_company_ids' => [$companyId],
            'actor_user_id' => $adminId,
            'active_role_id' => $salesRoleId,
            'org_scope_ltree' => 'hq.sales.enterprise',
        ];
        [$viewRepo, $shareRepo] = $this->createRlsEnforcingRepositories($gucState);

        $fieldPolicyResolver = new class($adminId) implements FieldPolicyResolver {
            public function __construct(private readonly string $adminId) {}

            public function resolveModes(EntityTypeKey $entityType, array $fields, OperationContext $ctx): array
            {
                $isAdmin = $ctx->actorUserId->value === $this->adminId;
                $modes = [];
                foreach ($fields as $field) {
                    $modes[$field] = match ($field) {
                        'margin_pct' => $isAdmin ? FieldAccessMode::EDITABLE : FieldAccessMode::HIDDEN,
                        'phone' => $isAdmin ? FieldAccessMode::EDITABLE : FieldAccessMode::MASKED,
                        default => FieldAccessMode::READ_ONLY,
                    };
                }

                return $modes;
            }
        };

        $catalog = new InMemoryEntityFieldCatalog();
        $catalog->registerEntity(
            EntityTypeKey::fromString('sales.deal'),
            'sales.deals',
            [
                new EntityFieldDefinition('title', 'title', 'text'),
                new EntityFieldDefinition('phone', 'phone', 'text'),
                new EntityFieldDefinition('margin_pct', 'margin_pct', 'numeric'),
            ],
        );

        $executor = new class implements SavedViewEntityExecutor {
            public function supports(EntityTypeKey $entityType): bool
            {
                return $entityType->value === 'sales.deal';
            }

            public function execute(EntityTypeKey $entityType, CompiledFilterQuery $compiledQuery, CursorPage $page, OperationContext $ctx): array
            {
                return [
                    'rows' => [
                        ['id' => '0194f3a0-7777-7000-8000-000000000001', 'title' => 'Enterprise Deal', 'phone' => '+79991234567'],
                    ],
                    'next_cursor' => null,
                ];
            }
        };

        $sanitizer = new ViewAstFlsSanitizer();
        $compiler = new PgFilterAstCompiler($catalog);
        $registry = new InMemorySavedViewExecutorRegistry([$executor]);
        $executionService = new SavedViewExecutionService($viewRepo, $shareRepo, $fieldPolicyResolver, $sanitizer, $compiler, $registry);

        $createAction = new CreateSavedViewAction($viewRepo, $fieldPolicyResolver, $sanitizer);
        $shareAction = new ShareSavedViewAction($viewRepo, $shareRepo);
        $listQuery = new ListSavedViewsQuery($viewRepo);
        $getQuery = new GetSavedViewQuery($viewRepo, $shareRepo);
        $executeQuery = new ExecuteSavedViewQuery($executionService);

        $adminCtx = $this->makeContext($companyId, $adminId, $salesRoleId, 'hq.sales');

        // Admin creates 1 private view and 1 shared view (referencing hidden-for-others field `margin_pct` + masked `phone`)
        $privateOut = $createAction->execute(new CreateSavedViewInput(
            entityType: 'sales.deal',
            title: 'Admin Private Deals',
            viewType: ViewType::Board,
            visibility: ViewVisibility::Private,
            filterAstJson: '{"combinator":"and","items":[{"field":"title","op":"contains","value":"Deal"}]}',
            displayFields: ['title'],
        ), $adminCtx);

        $sharedOut = $createAction->execute(new CreateSavedViewInput(
            entityType: 'sales.deal',
            title: 'Sales Dept Pipeline',
            viewType: ViewType::List,
            visibility: ViewVisibility::Shared,
            filterAstJson: '{"combinator":"and","items":[{"field":"title","op":"eq","value":"Enterprise Deal"},{"field":"margin_pct","op":"gt","value":10}]}',
            sortSpecJson: '[{"field":"margin_pct","direction":"desc"},{"field":"title","direction":"asc"}]',
            displayFields: ['title', 'phone', 'margin_pct'],
        ), $adminCtx);

        $shareOut = $shareAction->execute(new ShareSavedViewInput(
            viewId: $sharedOut->viewId,
            expectedVersion: 1,
            sharesJson: '[{"target_kind":"department","target_ref":"hq.sales","can_edit":false}]',
        ), $adminCtx);
        self::assertSame(2, $shareOut->version);
        self::assertCount(1, $shareOut->shares);

        // Sales user in `hq.sales.enterprise` sees ONLY the shared view (never the private view)
        $gucState['actor_user_id'] = $salesUserId;
        $gucState['active_role_id'] = $salesRoleId;
        $gucState['org_scope_ltree'] = 'hq.sales.enterprise';
        $salesCtx = $this->makeContext($companyId, $salesUserId, $salesRoleId, 'hq.sales.enterprise');

        $visibleToSales = $listQuery->execute(new ListSavedViewsInput(limit: 200), $salesCtx);
        self::assertCount(1, $visibleToSales->items);
        self::assertSame($sharedOut->viewId, $visibleToSales->items[0]['view_id']);

        $execOut = $executeQuery->execute(new ExecuteSavedViewInput(viewId: $sharedOut->viewId, limit: 200), $salesCtx);
        self::assertSame(['phone'], $execOut->_fls_masked_fields);
        self::assertSame('***', $execOut->rows[0]['phone']);
        self::assertArrayNotHasKey('margin_pct', $execOut->rows[0]);
        $projected = (new SavedViewResponseProjector())->projectExecution($execOut);
        self::assertSame(['phone'], $projected['_fls_masked_fields']);
        self::assertSame('***', $projected['rows'][0]['phone']);
        self::assertArrayNotHasKey('margin_pct', $projected['rows'][0]);

        // Invalid ltree target_ref for department share is rejected before SQL layer
        try {
            $ignored = $shareAction->execute(new ShareSavedViewInput(
                viewId: $sharedOut->viewId,
                expectedVersion: 2,
                sharesJson: '[{"target_kind":"department","target_ref":"hq.sales; DROP TABLE","can_edit":false}]',
            ), $adminCtx);
            unset($ignored);
            self::fail('Expected invalid department ltree share target_ref to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('views.invalid_share_rule', $problem->errorCode);
        }

        // Outsider user in `hq.hr` sees 0 views and cannot get/execute either view
        $gucState['actor_user_id'] = $outsiderUserId;
        $gucState['active_role_id'] = $outsiderRoleId;
        $gucState['org_scope_ltree'] = 'hq.hr';
        $outsiderCtx = $this->makeContext($companyId, $outsiderUserId, $outsiderRoleId, 'hq.hr');

        self::assertSame([], $listQuery->execute(new ListSavedViewsInput(), $outsiderCtx)->items);
        try {
            $ignored = $getQuery->execute(new GetSavedViewInput($privateOut->viewId), $outsiderCtx);
            unset($ignored);
            self::fail('Expected outsider to be denied private view access.');
        } catch (DomainProblem $problem) {
            self::assertContains($problem->httpStatus(), [403, 404]);
        }

        // 3. Verify ManifestCompiler compiles all 6 views_* MCP tools deterministically without dots
        if (function_exists('mb_convert_encoding') && class_exists(SdkManifestBridge::class)) {
            $bridge = new SdkManifestBridge();
            $specs = $bridge->bridgeManifests([new SavedViewsModuleManifest()], 'crm');
            $compilerCli = new ManifestCompiler();
            $cfg = $bridge->makeCompilerConfig('crm', '/tmp/views-test-contracts', '/tmp/views-flex_manifest.php');
            $compiled = $compilerCli->compile($specs, $cfg);
            self::assertSame(7, $compiled->operationsCount);
            self::assertSame(6, $compiled->mcpToolsCount);
            foreach ([
                'views_list_saved_views',
                'views_get_saved_view',
                'views_execute_saved_view',
                'views_create_saved_view',
                'views_update_saved_view',
                'views_delete_saved_view',
            ] as $expectedTool) {
                self::assertStringContainsString('"'.$expectedTool.'"', $compiled->mcpToolsJson);
            }
        }
    }

    public function test_cannot_mutate_another_users_private_view_or_stale_version(): void
    {
        $companyId = '0194f3a0-2111-7000-8000-000000000021';
        $ownerId = '0194f3a0-9101-7000-8000-000000000091';
        $otherId = '0194f3a0-9102-7000-8000-000000000092';
        $roleId = '0194f3a0-8101-7000-8000-000000000081';

        $gucState = [
            'company_id' => $companyId,
            'visible_company_ids' => [$companyId],
            'actor_user_id' => $ownerId,
            'active_role_id' => $roleId,
            'org_scope_ltree' => 'hq',
        ];
        [$viewRepo, $shareRepo] = $this->createRlsEnforcingRepositories($gucState);
        $fieldPolicyResolver = new class implements FieldPolicyResolver {
            public function resolveModes(EntityTypeKey $entityType, array $fields, OperationContext $ctx): array
            {
                $out = [];
                foreach ($fields as $field) {
                    $out[$field] = FieldAccessMode::EDITABLE;
                }

                return $out;
            }
        };
        $sanitizer = new ViewAstFlsSanitizer();

        $createAction = new CreateSavedViewAction($viewRepo, $fieldPolicyResolver, $sanitizer);
        $updateAction = new UpdateSavedViewAction($viewRepo, $shareRepo, $fieldPolicyResolver, $sanitizer);
        $deleteAction = new DeleteSavedViewAction($viewRepo);

        $ownerCtx = $this->makeContext($companyId, $ownerId, $roleId, 'hq');
        $otherCtx = $this->makeContext($companyId, $otherId, $roleId, 'hq');

        $created = $createAction->execute(new CreateSavedViewInput(
            entityType: 'tasks.task',
            title: 'My Private Tasks',
            viewType: ViewType::List,
            visibility: ViewVisibility::Private,
            displayFields: ['title'],
        ), $ownerCtx);

        // 1. Stale OCC version -> 409 views.version_conflict
        $updated = $updateAction->execute(new UpdateSavedViewInput(
            viewId: $created->viewId,
            expectedVersion: 1,
            title: 'My Private Tasks v2',
        ), $ownerCtx);
        self::assertSame(2, $updated->version);

        try {
            $ignored = $updateAction->execute(new UpdateSavedViewInput(
                viewId: $created->viewId,
                expectedVersion: 1,
                title: 'Stale Update',
            ), $ownerCtx);
            unset($ignored);
            self::fail('Expected 409 views.version_conflict on stale OCC version.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('views.version_conflict', $problem->errorCode);
        }

        // 2. Another user attempting to mutate or delete owner's private view -> denied (403/404)
        $gucState['actor_user_id'] = $otherId;
        foreach ([
            static fn () => $updateAction->execute(new UpdateSavedViewInput($created->viewId, 2, 'Hijacked'), $otherCtx),
            static fn () => $deleteAction->execute(new DeleteSavedViewInput($created->viewId), $otherCtx),
        ] as $mutation) {
            try {
                $mutation();
                self::fail('Expected mutation of another user private view to fail.');
            } catch (DomainProblem $problem) {
                self::assertContains($problem->httpStatus(), [403, 404]);
            }
        }
    }

    /**
     * @param array{company_id: string, visible_company_ids: list<string>, actor_user_id: string, active_role_id: string, org_scope_ltree: string} $gucState
     * @return array{0: SavedViewRepository, 1: SavedViewShareRepository}
     */
    private function createRlsEnforcingRepositories(array &$gucState): array
    {
        /** @var array<string, SavedView> $views */
        $views = [];
        /** @var array<string, list<SavedViewShare>> $shares */
        $shares = [];

        $isVisible = static function (SavedView $view) use (&$gucState, &$shares): bool {
            $visibleCompany = $view->companyId === $gucState['company_id']
                || in_array($view->companyId, $gucState['visible_company_ids'], true);
            if (! $visibleCompany) {
                return false;
            }
            if ($view->isOwnedBy($gucState['actor_user_id'])) {
                return true;
            }
            if (! $view->isShared()) {
                return false;
            }
            foreach ($shares[$view->id] ?? [] as $share) {
                $matched = match ($share->targetKind) {
                    ShareTargetKind::User => strtolower($share->targetRef) === strtolower($gucState['actor_user_id']),
                    ShareTargetKind::Role => strtolower($share->targetRef) === strtolower($gucState['active_role_id']),
                    ShareTargetKind::Company => strtolower($share->targetRef) === strtolower($view->companyId),
                    ShareTargetKind::Department => $gucState['org_scope_ltree'] === $share->targetRef
                        || str_starts_with($gucState['org_scope_ltree'], $share->targetRef.'.'),
                };
                if ($matched) {
                    return true;
                }
            }

            return false;
        };

        $viewRepo = new class($views, $isVisible) implements SavedViewRepository {
            /** @var array<string, SavedView> */
            private array $store;

            /** @param array<string, SavedView> $store */
            public function __construct(
                array &$store,
                private readonly Closure $isVisible,
            ) {
                $this->store = &$store;
            }

            public function findById(string $viewId): ?array
            {
                $view = $this->store[$viewId] ?? null;

                return $view !== null && ($this->isVisible)($view) ? $view->toRecord() : null;
            }

            public function listVisible(?EntityTypeKey $entityType = null, ?string $afterId = null, int $limit = 50): array
            {
                $result = [];
                foreach ($this->store as $view) {
                    if (! ($this->isVisible)($view)) {
                        continue;
                    }
                    if ($entityType !== null && ! $view->entityType->equals($entityType)) {
                        continue;
                    }
                    if ($afterId !== null && strcmp($view->id, $afterId) <= 0) {
                        continue;
                    }
                    $result[] = $view->toRecord();
                }

                return array_slice($result, 0, $limit);
            }

            public function insert(array $view): array
            {
                $entity = SavedView::fromRecord($view);
                $this->store[$entity->id] = $entity;

                return $entity->toRecord();
            }

            public function updateWithOcc(array $view, int $expectedVersion): array
            {
                $entity = SavedView::fromRecord($view);
                $current = $this->store[$entity->id] ?? null;
                if ($current === null || $current->version !== $expectedVersion) {
                    throw new DomainProblem(
                        category: \FlexChassis\Kernel\Problem\ProblemCategory::Conflict,
                        errorCode: 'views.version_conflict',
                        detail: 'Version conflict.',
                    );
                }
                $this->store[$entity->id] = $entity;

                return $entity->toRecord();
            }

            public function delete(string $viewId): bool
            {
                if (! isset($this->store[$viewId])) {
                    return false;
                }
                unset($this->store[$viewId]);

                return true;
            }
        };

        $shareRepo = new class($shares) implements SavedViewShareRepository {
            /** @var array<string, list<SavedViewShare>> */
            private array $store;

            /** @param array<string, list<SavedViewShare>> $store */
            public function __construct(array &$store)
            {
                $this->store = &$store;
            }

            public function findByViewId(string $savedViewId): array
            {
                return array_map(
                    static fn (SavedViewShare $share): array => $share->toRecord(),
                    $this->store[$savedViewId] ?? [],
                );
            }

            public function replaceShares(string $savedViewId, string $companyId, array $shares): array
            {
                $entities = array_map(
                    static fn (array $record): SavedViewShare => SavedViewShare::fromRecord($record),
                    array_values($shares),
                );
                $this->store[$savedViewId] = $entities;

                return array_map(
                    static fn (SavedViewShare $share): array => $share->toRecord(),
                    $entities,
                );
            }
        };

        return [$viewRepo, $shareRepo];
    }

    private function makeContext(string $companyId, string $actorId, string $roleId, string $orgLtree): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString('0194f3a0-0101-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: UuidV7::fromString($roleId),
            orgScopeLtree: $orgLtree,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-0105-7000-8000-000000000005'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'mcp',
        );
    }

    /**
     * @param list<string> $statements
     */
    private function createRecordingConnection(int &$txDepth, array &$statements, string $databaseName): ConnectionInterface
    {
        return new class($txDepth, $statements, $databaseName) implements ConnectionInterface {
            private int $depthRef;

            /** @var list<string> */
            private array $statementsRef;

            /** @param list<string> $statements */
            public function __construct(
                int &$txDepth,
                array &$statements,
                private readonly string $dbName,
            ) {
                $this->depthRef = &$txDepth;
                $this->statementsRef = &$statements;
            }

            public function getDatabaseName(): string
            {
                return $this->dbName;
            }

            public function table($table, $as = null)
            {
                throw new RuntimeException('Unused.');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                return true;
            }

            public function update($query, $bindings = []): int
            {
                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->statementsRef[] = (string) $query;

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return 0;
            }

            public function unprepared($query): bool
            {
                $this->statementsRef[] = (string) $query;

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void
            {
                ++$this->depthRef;
            }

            public function commit(): void
            {
                $this->depthRef = max(0, $this->depthRef - 1);
            }

            public function rollBack($toLevel = null): void
            {
                $this->depthRef = 0;
            }

            public function transactionLevel(): int
            {
                return $this->depthRef;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }
        };
    }
}
