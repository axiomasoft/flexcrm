<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Spreadsheets\Domain\Projection\SparseWorkbookLimits;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use stdClass;
use Vaulter\Sheets\Contracts\WorkbookRuntime;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class GuardedWorkbookRuntime implements WorkbookRuntime
{
    public function __construct(private WorkbookRuntime $upstream, private OutsideDatabaseTransaction $transactions) {}

    public function exchange(stdClass $request): stdClass
    {
        $this->transactions->assertIdle();
        if (!($request->workbook ?? null) instanceof stdClass) {
            throw new WorkbookProblem('unsupported_content', 422);
        }
        try {
            SparseWorkbookLimits::check($request->workbook);
        } catch (DomainProblem $problem) {
            // The upstream projector retries 413 by splitting selectors. A workbook-wide limit
            // cannot be fixed by splitting a range.
            if (($request->selector->sparse ?? false) === true && $problem->httpStatus() === 413) {
                throw new WorkbookProblem('projection_limit_exceeded', 413, $problem->context);
            }
            throw new WorkbookProblem($problem->legacyV1Code() ?? $problem->errorCode, $problem->httpStatus(), $problem->context);
        }
        $reply = $this->upstream->exchange($request);
        try {
            if (($reply->workbook ?? null) instanceof stdClass) {
                SparseWorkbookLimits::check($reply->workbook);
            }
            foreach ($reply->data->ranges ?? [] as $range) {
                foreach ($range->cells ?? [] as $cell) {
                    foreach (['literal', 'formula', 'value', 'display_text'] as $field) {
                        SparseWorkbookLimits::checkText($cell->{$field} ?? null);
                    }
                }
            }
        } catch (DomainProblem $problem) {
            throw new WorkbookProblem($problem->legacyV1Code() ?? $problem->errorCode, $problem->httpStatus(), $problem->context);
        }

        return $reply;
    }
}
