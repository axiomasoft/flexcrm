<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

final readonly class ApplySheetProposalOutput
{
    /**
     * @param list<array<string, mixed>> $appliedCells
     * @param list<string> $outboxEvents
     */
    public function __construct(
        public string $nodeId,
        public string $sheetId,
        public int $workbookRev,
        public array $appliedCells,
        public array $outboxEvents,
    ) {}
}
