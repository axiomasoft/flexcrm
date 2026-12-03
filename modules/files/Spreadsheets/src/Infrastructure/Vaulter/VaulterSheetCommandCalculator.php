<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculator;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetMarker;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use stdClass;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Sheets\Actions\WorkbookCommandCandidate;
use Vaulter\Sheets\Actions\WorkbookFormulaBindings;
use Vaulter\Sheets\Content\WorkbookCodec;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class VaulterSheetCommandCalculator implements SheetCommandCalculator
{
    public function __construct(
        private WorkbookCodec $codec,
        private WorkbookCommandCandidate $candidate,
    ) {}

    public function snapshot(SheetCommandState $base): stdClass
    {
        if (!$base->content instanceof DocumentContent) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
        }

        try {
            return $this->codec->snapshot($base->content);
        } catch (WorkbookProblem $problem) {
            throw SpreadsheetsProblems::fromCode($problem->problem, $problem->status, $problem->detail);
        }
    }

    /** @return array{content: object, changed_ranges: list<mixed>, checks: ?stdClass} */
    public function apply(
        SheetTarget $target,
        SheetCommandState $base,
        stdClass $prepared,
        SheetMarker $marker,
        SheetCommandInput $input,
        string $id,
    ): array {
        if (!$base->content instanceof DocumentContent) {
            throw SpreadsheetsProblems::fromCode('unsupported_content', 422);
        }
        $context = FilesSheetTarget::drive($target);
        $wireMarker = new WorkbookMarker($marker->generation, $marker->position, $marker->sha256);
        $wireCommand = new WorkbookCommand(
            $input->command->id,
            $input->command->policy,
            $input->command->generation,
            $input->command->ifMatch,
            $input->command->commands,
        );

        try {
            [$content, $applied, $response] = $this->candidate->apply(
                $context, $base->content, $prepared, $wireMarker, $wireCommand, $id,
            );
            $formula = $input->command->commands[0];
            if (count($input->command->commands) === 1 && $formula->kind === 'fill_formula' && ($formula->expression->op ?? null) === 'add') {
                if (!($response->checks ?? null) instanceof stdClass) {
                    throw SpreadsheetsProblems::fromCode('runtime_failed', 503);
                }
                $response->checks->formula_bindings = WorkbookFormulaBindings::capture($formula, $applied->value(), $response);
            }
        } catch (WorkbookProblem $problem) {
            throw SpreadsheetsProblems::fromCode($problem->problem, $problem->status, $problem->detail);
        }

        return [
            'content' => $content,
            'changed_ranges' => $response->changed_ranges ?? [],
            'checks' => $response->checks ?? null,
        ];
    }
}
