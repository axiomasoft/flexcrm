<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use Closure;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetDocumentMutationPort;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetLockedMutationPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetTarget;
use Vaulter\Documents\Contracts\LockedDocumentMutation;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class SheetDocumentMutations implements SheetDocumentMutationPort
{
    public function __construct(
        private SheetTenantTransactions $transactions,
        private DocumentsManager $documents,
        private OperationRunner $operations,
    ) {}

    /** @template T
     * @param Closure(SheetLockedMutationPort): T $work
     * @return T
     */
    public function run(SheetScope $scope, SheetTarget $target, Closure $work): mixed
    {
        $scopeContext = FilesSheetScope::context($scope);
        $driveContext = FilesSheetTarget::drive($target);
        $node = $target->nodeId();

        try {
            return $this->transactions->run($scopeContext, fn () => $this->operations->write(
                new OperationSpec('documents.documents.atomic_mutation', new ModuleId('documents')),
                $driveContext->operation,
                fn () => $this->documents->forContext($driveContext)->mutateForRelatedWrite(
                    $node,
                    fn (LockedDocumentMutation $locked) => $work(new VaulterSheetLockedMutation($locked)),
                ),
            ));
        } catch (NodeNotFoundException) {
            throw new SpreadsheetProblem('forbidden', 403);
        } catch (WorkbookProblem $problem) {
            throw new SpreadsheetProblem($problem->problem, $problem->status, $problem->detail);
        }
    }
}
