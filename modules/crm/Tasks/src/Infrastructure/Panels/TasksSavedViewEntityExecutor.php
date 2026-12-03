<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Panels;

use Closure;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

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
        [$pdoSql, $pdoBindings] = self::toPositionalBindings($compiledQuery->sql, $compiledQuery->bindings);
        $rows = $conn->select($pdoSql, $pdoBindings, false);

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

    /**
     * Translates PostgreSQL `$1, $2, ...` parameter placeholders outside SQL string literals
     * into PDO-compatible positional `?` placeholders while preserving binding order/occurrences.
     *
     * @param list<string|int|bool|null> $bindings
     * @return array{0: string, 1: list<string|int|bool|null>}
     */
    private static function toPositionalBindings(string $sql, array $bindings): array
    {
        /** @var list<string|int|bool|null> $positional */
        $positional = [];

        $translated = preg_replace_callback(
            "/'(?:[^']|'')*'|\\\$([1-9][0-9]*)/",
            static function (array $matches) use ($bindings, &$positional): string {
                if (! isset($matches[1]) || $matches[1] === '') {
                    return $matches[0];
                }

                $idx = (int) $matches[1] - 1;
                if (! array_key_exists($idx, $bindings)) {
                    throw new InvalidArgumentException(sprintf(
                        'Missing SQL binding for placeholder "$%s".',
                        $matches[1],
                    ));
                }

                $positional[] = $bindings[$idx];

                return '?';
            },
            $sql,
        );

        if (! is_string($translated)) {
            throw new InvalidArgumentException('Failed to translate positional SQL placeholders.');
        }

        return [$translated, $positional];
    }
}
