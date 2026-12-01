<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Command\Services;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\ConditionalFormattingShift;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculatorPort;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetMarker;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJsonPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort;
use stdClass;

final readonly class CalculateSheetCommandService
{
    public function __construct(
        private IdleTransactionPort $transactions,
        private SheetCommandCalculatorPort $calculator,
        private ConditionalFormattingShift $formatting,
        private CanonicalJsonPort $json,
    ) {}

    /** @return array{content: object, changed_ranges: list<mixed>, checks: ?stdClass} */
    public function apply(SheetTarget $target, SheetCommandState $base, SheetCommandInput $input, string $id): array
    {
        $this->transactions->assertIdle();
        $snapshot = $this->calculator->snapshot($base);
        $prepared = $this->formatting->prepare($snapshot, $input->command->commands, $input->detachFormatting);
        $sha = $prepared === $snapshot ? $base->marker->sha256 : $this->json->sha256($prepared);
        $marker = new SheetMarker($base->marker->generation, $base->marker->position, $sha);

        return $this->calculator->apply($target, $base, $prepared, $marker, $input, $id);
    }
}
