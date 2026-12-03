<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetLockedMutation;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetMarker;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use Illuminate\Database\Connection;
use LogicException;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Documents\Contracts\LockedDocumentMutation;
use Vaulter\Sheets\Content\WorkbookContent;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class VaulterSheetLockedMutation implements SheetLockedMutation
{
    public function __construct(public LockedDocumentMutation $locked) {}

    public static function connection(SheetLockedMutation $mutation): Connection
    {
        if (!$mutation instanceof self) {
            throw new LogicException('Spreadsheet journal requires a Vaulter locked mutation.');
        }

        return $mutation->locked->connection();
    }

    public function snapshot(): SheetCommandState
    {
        $state = $this->locked->snapshot();

        return new SheetCommandState(
            documentId: $state->documentId,
            nodeId: $state->nodeId,
            type: $state->type,
            writeMode: $state->writeMode,
            protocol: $state->protocol,
            pending: $state->pending,
            marker: new SheetMarker($state->generation, $state->position, $state->content->contentHash()),
            isWorkbookContent: $state->content instanceof WorkbookContent,
            content: $state->content,
        );
    }

    public function replace(object $content, int $expectedPosition): SheetMarker
    {
        if (!$content instanceof DocumentContent) {
            throw new LogicException('Spreadsheet replace requires a Vaulter DocumentContent.');
        }
        try {
            $next = $this->locked->replace($content, $expectedPosition);
        } catch (WorkbookProblem $problem) {
            throw SpreadsheetsProblems::fromCode($problem->problem, $problem->status, $problem->detail);
        }

        return new SheetMarker($next->generation, $next->position, $next->content->contentHash());
    }
}
