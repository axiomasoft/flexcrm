<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Panels;

use Closure;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\CursorPage;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Tasks consumer adapter executing `tasks.task` SavedViews queries via the SavedViews platform contract.
 */
final readonly class TasksSavedViewEntityExecutor implements SavedViewEntityExecutor
{
    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function supports(EntityTypeKey $entityType): bool
    {
        return $entityType->value === 'tasks.task';
    }

    public function execute(
        EntityTypeKey $entityType,
        CompiledFilterQuery $compiledQuery,
        CursorPage $page,
        OperationContext $ctx,
    ): array {
        $conn = $this->db instanceof Closure ? ($this->db)() : $this->db;
        $rows = $conn->select($compiledQuery->sql, $compiledQuery->bindings, false);

        $normalized = [];
        foreach ($rows as $row) {
            $normalized[] = is_object($row) ? get_object_vars($row) : (array) $row;
        }

        $lastRow = $normalized !== [] ? $normalized[count($normalized) - 1] : null;
        $nextCursor = count($normalized) === $page->limit && is_array($lastRow) && isset($lastRow['id'])
            ? (string) $lastRow['id']
            : null;

        return [
            'rows' => $normalized,
            'next_cursor' => $nextCursor,
        ];
    }
}
