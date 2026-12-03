<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewType;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

/**
 * PostgreSQL 19 repository for `views.saved_views` enforcing OCC and InitPlan RLS.
 */
final readonly class PgSavedViewRepository implements SavedViewRepository
{
    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     * @param (Closure(): ?ScopeContext)|null $scopeResolver
     * @param (Closure(): ?int)|null $wireRemainingBudgetMsProbe
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
        private ?Closure $scopeResolver = null,
        private ?Closure $wireRemainingBudgetMsProbe = null,
    ) {}

    public function findById(string $viewId): ?SavedView
    {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        $sql = <<<'SQL'
            SELECT id,
                   company_id,
                   entity_type,
                   owner_user_id,
                   title,
                   view_type,
                   visibility,
                   creator_timezone,
                   filter_ast::text AS filter_ast_json,
                   sort_spec::text AS sort_spec_json,
                   display_fields::text AS display_fields_json,
                   version,
                   created_at,
                   updated_at
              FROM views.saved_views
             WHERE id = ?::uuid
            SQL;

        $row = ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn))
            ? TenantSqlTransaction::readOnly(
                $conn,
                $scopeCtx,
                static fn (ConnectionInterface $txDb): mixed => $txDb->selectOne($sql, [$viewId], false),
            )
            : $conn->selectOne($sql, [$viewId], false);

        return $row === null ? null : self::hydrateRow($row);
    }

    public function listVisible(
        ?EntityTypeKey $entityType = null,
        ?string $afterId = null,
        int $limit = 50,
    ): array {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;
        $clampedLimit = max(1, min(100, $limit));

        $where = ['TRUE'];
        /** @var list<string|int> $bindings */
        $bindings = [];

        if ($entityType !== null) {
            $where[] = 'entity_type = ?';
            $bindings[] = $entityType->value;
        }

        if ($afterId !== null && $afterId !== '') {
            $where[] = 'id > ?::uuid';
            $bindings[] = $afterId;
        }

        $bindings[] = $clampedLimit;

        $sql = sprintf(
            <<<'SQL'
                SELECT id,
                       company_id,
                       entity_type,
                       owner_user_id,
                       title,
                       view_type,
                       visibility,
                       creator_timezone,
                       filter_ast::text AS filter_ast_json,
                       sort_spec::text AS sort_spec_json,
                       display_fields::text AS display_fields_json,
                       version,
                       created_at,
                       updated_at
                  FROM views.saved_views
                 WHERE %s
                 ORDER BY id ASC
                 LIMIT ?
                SQL,
            implode(' AND ', $where),
        );

        $rows = ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn))
            ? TenantSqlTransaction::readOnly(
                $conn,
                $scopeCtx,
                static fn (ConnectionInterface $txDb): array => $txDb->select($sql, $bindings, false),
            )
            : $conn->select($sql, $bindings, false);

        $result = [];
        foreach ($rows as $row) {
            $hydrated = self::hydrateRow($row);
            if ($hydrated !== null) {
                $result[] = $hydrated;
            }
        }

        return $result;
    }

    public function insert(SavedView $view): SavedView
    {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        if ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
            return TenantSqlTransaction::run(
                $conn,
                $scopeCtx,
                static fn (ConnectionInterface $txDb): SavedView => self::executeInsert($txDb, $view),
            );
        }

        return self::executeInsert($conn, $view);
    }

    public function updateWithOcc(SavedView $view, int $expectedVersion): SavedView
    {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        try {
            if ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
                return TenantSqlTransaction::run(
                    $conn,
                    $scopeCtx,
                    static fn (ConnectionInterface $txDb): SavedView => self::executeUpdateWithOcc($txDb, $view, $expectedVersion),
                );
            }

            return self::executeUpdateWithOcc($conn, $view, $expectedVersion);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '55P03') {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'views.version_conflict',
                    detail: sprintf('Concurrent update conflict on saved view "%s".', $view->id),
                    context: ['view_id' => $view->id],
                    previous: $e,
                );
            }
            throw $e;
        }
    }

    public function delete(string $viewId): bool
    {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        $work = static fn (ConnectionInterface $db): bool => $db->delete(
            'DELETE FROM views.saved_views WHERE id = ?::uuid',
            [$viewId],
        ) === 1;

        if ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
            return TenantSqlTransaction::run($conn, $scopeCtx, $work);
        }

        return $work($conn);
    }

    private static function executeInsert(ConnectionInterface $db, SavedView $view): SavedView
    {
        $db->statement(
            <<<'SQL'
            INSERT INTO views.saved_views (
                id, company_id, entity_type, owner_user_id, title,
                view_type, visibility, creator_timezone,
                filter_ast, sort_spec, display_fields,
                version, created_at, updated_at
            ) VALUES (
                ?::uuid, ?::uuid, ?, ?::uuid, ?,
                ?, ?, ?,
                ?::jsonb, ?::jsonb, ?::jsonb,
                ?, ?::timestamptz, ?::timestamptz
            )
            SQL,
            [
                $view->id,
                $view->companyId,
                $view->entityType->value,
                $view->ownerUserId,
                $view->title,
                $view->viewType->value,
                $view->visibility->value,
                $view->creatorTimezone,
                json_encode($view->filterAst, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($view->sortSpec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($view->displayFields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $view->version,
                $view->createdAt->format('Y-m-d\TH:i:s.uP'),
                $view->updatedAt->format('Y-m-d\TH:i:s.uP'),
            ],
        );

        return $view;
    }

    private static function executeUpdateWithOcc(ConnectionInterface $db, SavedView $view, int $expectedVersion): SavedView
    {
        $existing = $db->selectOne(
            'SELECT version FROM views.saved_views WHERE id = ?::uuid FOR UPDATE NOWAIT',
            [$view->id],
            false,
        );

        if ($existing === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'views.not_found',
                detail: sprintf('Saved view "%s" was not found.', $view->id),
                context: ['view_id' => $view->id],
            );
        }

        $actualVersion = (int) (is_object($existing) ? ($existing->version ?? 0) : ($existing['version'] ?? 0));
        if ($actualVersion !== $expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'views.version_conflict',
                detail: sprintf(
                    'Optimistic concurrency conflict on saved view "%s": expected %d, actual %d.',
                    $view->id,
                    $expectedVersion,
                    $actualVersion,
                ),
                context: [
                    'view_id' => $view->id,
                    'expected_version' => $expectedVersion,
                    'actual_version' => $actualVersion,
                ],
            );
        }

        $newVersion = $actualVersion + 1;
        $affected = $db->update(
            <<<'SQL'
            UPDATE views.saved_views
               SET title = ?,
                   view_type = ?,
                   visibility = ?,
                   creator_timezone = ?,
                   filter_ast = ?::jsonb,
                   sort_spec = ?::jsonb,
                   display_fields = ?::jsonb,
                   version = ?,
                   updated_at = ?::timestamptz
             WHERE id = ?::uuid
               AND version = ?
            SQL,
            [
                $view->title,
                $view->viewType->value,
                $view->visibility->value,
                $view->creatorTimezone,
                json_encode($view->filterAst, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($view->sortSpec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($view->displayFields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $newVersion,
                $view->updatedAt->format('Y-m-d\TH:i:s.uP'),
                $view->id,
                $expectedVersion,
            ],
        );

        if ($affected !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'views.version_conflict',
                detail: sprintf('Optimistic concurrency conflict while updating saved view "%s".', $view->id),
                context: ['view_id' => $view->id],
            );
        }

        return new SavedView(
            id: $view->id,
            companyId: $view->companyId,
            entityType: $view->entityType,
            ownerUserId: $view->ownerUserId,
            title: $view->title,
            viewType: $view->viewType,
            visibility: $view->visibility,
            creatorTimezone: $view->creatorTimezone,
            filterAst: $view->filterAst,
            sortSpec: $view->sortSpec,
            displayFields: $view->displayFields,
            version: $newVersion,
            createdAt: $view->createdAt,
            updatedAt: $view->updatedAt,
        );
    }

    private static function hydrateRow(mixed $row): ?SavedView
    {
        $data = is_object($row) ? get_object_vars($row) : (is_array($row) ? $row : null);
        if ($data === null) {
            return null;
        }

        $viewType = ViewType::tryFrom((string) ($data['view_type'] ?? 'list'));
        $visibility = ViewVisibility::tryFrom((string) ($data['visibility'] ?? 'private'));
        if ($viewType === null || $visibility === null) {
            return null;
        }

        $filterAst = json_decode((string) ($data['filter_ast_json'] ?? '{}'), true, 64, JSON_THROW_ON_ERROR);
        $sortSpec = json_decode((string) ($data['sort_spec_json'] ?? '[]'), true, 64, JSON_THROW_ON_ERROR);
        $displayFields = json_decode((string) ($data['display_fields_json'] ?? '[]'), true, 64, JSON_THROW_ON_ERROR);

        return new SavedView(
            id: (string) $data['id'],
            companyId: (string) $data['company_id'],
            entityType: EntityTypeKey::fromString((string) $data['entity_type']),
            ownerUserId: (string) $data['owner_user_id'],
            title: (string) ($data['title'] ?? ''),
            viewType: $viewType,
            visibility: $visibility,
            creatorTimezone: (string) ($data['creator_timezone'] ?? 'UTC'),
            filterAst: is_array($filterAst) ? $filterAst : [],
            sortSpec: is_array($sortSpec) ? array_values($sortSpec) : [],
            displayFields: is_array($displayFields) ? array_values(array_map(strval(...), $displayFields)) : [],
            version: (int) ($data['version'] ?? 1),
            createdAt: new DateTimeImmutable((string) ($data['created_at'] ?? 'now')),
            updatedAt: new DateTimeImmutable((string) ($data['updated_at'] ?? 'now')),
        );
    }

    private function resolveConnection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }

    private function assertWireDeadlineBudget(): void
    {
        if ($this->wireRemainingBudgetMsProbe === null) {
            return;
        }

        $remainingMs = ($this->wireRemainingBudgetMsProbe)();
        if ($remainingMs !== null && $remainingMs < ExposeWire::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'views.deadline_exceeded',
                detail: sprintf(
                    'Wire deadline budget (%dms) is below minimum receiver reserve (%dms).',
                    $remainingMs,
                    ExposeWire::MIN_RECEIVER_BUDGET_MS,
                ),
            );
        }
    }
}
