<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;

/**
 * Parameterized PostgreSQL query produced by `PgFilterAstCompiler` (`$1, $2, ...` bindings).
 */
final readonly class CompiledFilterQuery
{
    /**
     * @param list<string|int|bool|null> $bindings
     * @param list<string> $selectColumns
     * @param list<string> $maskedFields
     */
    public function __construct(
        public string $sql,
        public string $whereClause,
        public string $orderByClause,
        public array $bindings,
        public array $selectColumns,
        public array $maskedFields = [],
        public ?PreparedAuthorization $authorization = null,
    ) {}
}
