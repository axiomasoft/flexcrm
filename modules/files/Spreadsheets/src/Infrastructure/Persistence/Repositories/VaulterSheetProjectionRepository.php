<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use Closure;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionResultDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetRangeDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Projection\SheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetTarget;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\NotADocumentException;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Projections\ReadCellProjection;
use Vaulter\Sheets\Queries\ReadWorkbookRange;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;

final readonly class VaulterSheetProjectionRepository implements SheetProjectionRepository
{
    private const string REPLICA = 'files_acl_replica';

    /** @param Closure(?string, ?string): Connection $readConnection */
    public function __construct(
        private SheetTenantTransactions $transactions,
        private DocumentsManager $documents,
        private ReadCellProjection $projections,
        private Container $container,
        private DatabaseOptions $options,
        private Closure $readConnection,
    ) {}

    public function read(SheetScope $scope, SheetTarget $target, SheetRangeDto $selection): SheetProjectionResultDto
    {
        $bounds = ReadCellProjection::bounds($selection->range);
        if ($bounds === null) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
        $scopeContext = FilesSheetScope::context($scope);
        $driveContext = FilesSheetTarget::drive($target);
        $node = $target->nodeId();

        $preferred = ($this->readConnection)($scopeContext->scopeId, $scopeContext->actorId);
        $standby = $preferred->getName() === self::REPLICA ? $preferred : null;
        try {
            return $this->transactions->run($scopeContext, function (Connection $primary) use (
                $driveContext, $node, $scopeContext, $selection, $bounds, $standby,
            ): SheetProjectionResultDto {
                if ($primary->scalar('SELECT pg_catalog.pg_is_in_recovery()', [], false) !== false) {
                    throw SpreadsheetsProblems::fromCode('projection_unavailable', 503);
                }
                // Vaulter metadata and its online ACL checks use the primary tenant frame.
                $document = $this->authorize($driveContext, $node);
                $head = $this->projections->ready($document) ?? throw SpreadsheetsProblems::fromCode('projection_pending', 409);
                $rectangle = [$selection->range => $bounds];
                $ranges = $standby === null
                    ? $this->projections->ranges($head, $selection->sheet, $rectangle, $selection->limit)
                    : $this->transactions->runOn($standby, $scopeContext, function (Connection $replica) use (
                        $document, $head, $rectangle, $selection,
                    ): array {
                        if ($replica->scalar('SELECT pg_catalog.pg_is_in_recovery()', [], false) !== true) {
                            throw SpreadsheetsProblems::fromCode('projection_unavailable', 503);
                        }
                        $database = new VaulterDatabase(
                            $this->options, new SheetProjectionDatabaseManager($replica), $this->container,
                        );
                        $reader = $this->container->make(ReadCellProjection::class, ['database' => $database]);
                        $replicaHead = $reader->ready($document);
                        if ($replicaHead === null || $replicaHead['id'] !== $head['id']) {
                            throw SpreadsheetsProblems::fromCode('projection_pending', 409);
                        }

                        return $reader->ranges($replicaHead, $selection->sheet, $rectangle, $selection->limit);
                    });
                if ($this->authorize($driveContext, $node) !== $document
                    || ($this->projections->ready($document)['id'] ?? null) !== $head['id']) {
                    throw SpreadsheetsProblems::fromCode('projection_pending', 409);
                }
                $marker = $head['marker'];

                return new SheetProjectionResultDto(
                    $marker->generation,
                    $marker->position,
                    $marker->sha256,
                    ReadWorkbookRange::selectFields($ranges, $selection->fields),
                );
            });
        } catch (WorkbookProblem $problem) {
            throw SpreadsheetsProblems::fromCode($problem->problem, $problem->status, $problem->detail);
        }
    }

    private function authorize(DriveContext $context, string $node): string
    {
        try {
            // Metadata checks Ability::View through Vaulter's online AccessResolver.
            $document = $this->documents->forContext($context)->metadata($node);
        } catch (NodeNotFoundException|NotADocumentException|PermissionDeniedException|ProfileRestrictionException) {
            throw SpreadsheetsProblems::fromCode('forbidden', 403);
        }
        if ($document->type !== SpreadsheetDocumentType::KEY) {
            throw SpreadsheetsProblems::fromCode('forbidden', 403);
        }

        return $document->documentId;
    }
}
