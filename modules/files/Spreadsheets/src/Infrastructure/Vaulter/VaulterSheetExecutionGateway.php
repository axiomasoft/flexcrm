<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SheetExecutionGateway;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Data\WorkbookMarker;

final class VaulterSheetExecutionGateway implements SheetExecutionGateway
{
    public function resolveTarget(ScopeContext $scope, object $driveContext, string $nodeId): array
    {
        if (!$driveContext instanceof DriveContext) {
            throw SpreadsheetsProblems::fromCode('forbidden', 403);
        }

        return [
            new FilesSheetScope($scope),
            new FilesSheetTarget($driveContext, $nodeId),
        ];
    }

    public function formatMarker(int $generation, int $position, string $contentHash): object
    {
        return new WorkbookMarker($generation, $position, $contentHash);
    }
}
