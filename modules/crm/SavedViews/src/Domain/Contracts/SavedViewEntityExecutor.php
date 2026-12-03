<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Modules\SavedViews\Domain\ValueObjects\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\CursorPage;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Domain-specific executor for running a compiled SavedView query against an entity source.
 */
interface SavedViewEntityExecutor
{
    public function supports(EntityTypeKey $entityType): bool;

    /**
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   next_cursor: ?string
     * }
     */
    public function execute(
        EntityTypeKey $entityType,
        CompiledFilterQuery $compiledQuery,
        CursorPage $page,
        OperationContext $ctx,
    ): array;
}
