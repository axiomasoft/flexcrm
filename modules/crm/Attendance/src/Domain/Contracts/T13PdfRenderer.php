<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use FlexCrm\Modules\Attendance\Domain\ValueObjects\T13FormColumns;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Renders unified Form № Т-13 (`t-13.typ`) to PDF/A-2b via `apps/files` (`files.templates.render_to_folder`).
 * Strictly executed OUTSIDE any open database transaction (`S04`).
 */
interface T13PdfRenderer
{
    /**
     * @param list<T13FormColumns> $rows
     * @return array{node_id: string, sha256: string, template: string}
     */
    #[\NoDiscard]
    public function renderToFolder(
        string $periodMonthYmd,
        array $rows,
        string $targetFolderNodeId,
        OperationContext $ctx,
    ): array;
}
