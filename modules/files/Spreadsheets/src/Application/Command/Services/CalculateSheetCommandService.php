<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Command\Services;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\ConditionalFormattingShift;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculator;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetMarker;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJson;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use stdClass;

final readonly class CalculateSheetCommandService
{
    public function __construct(
        private IdleTransaction $transactions,
        private SheetCommandCalculator $calculator,
        private ConditionalFormattingShift $formatting,
        private CanonicalJson $json,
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
