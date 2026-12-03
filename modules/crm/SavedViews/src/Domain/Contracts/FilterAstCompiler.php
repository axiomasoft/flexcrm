<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\SanitizedViewQuery;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Compiles a sanitized `FilterQuerySpec` AST into a strictly parameterized PostgreSQL query (`$1, $2, ...`).
 */
interface FilterAstCompiler
{
    #[\NoDiscard]
    public function compile(
        EntityTypeKey $entityType,
        SanitizedViewQuery $sanitized,
        ?CursorPage $page = null,
        ?DateTimeImmutable $clock = null,
    ): CompiledFilterQuery;
}
