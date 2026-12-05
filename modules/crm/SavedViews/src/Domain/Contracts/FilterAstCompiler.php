<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Compiles a sanitized `FilterQuerySpec` AST into a strictly parameterized PostgreSQL query (`$1, $2, ...`).
 */
interface FilterAstCompiler
{
    /**
     * @param list<string> $companyIds View company scope. Empty omits the predicate for callers that are not the execute path.
     */
    #[\NoDiscard]
    public function compile(
        EntityTypeKey $entityType,
        SanitizedViewQuery $sanitized,
        ?CursorPage $page = null,
        ?DateTimeImmutable $clock = null,
        array $companyIds = [],
    ): CompiledFilterQuery;
}
