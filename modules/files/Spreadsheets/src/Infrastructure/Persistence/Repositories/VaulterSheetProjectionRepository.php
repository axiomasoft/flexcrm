<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionResultDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetRangeDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Projection\SheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetTarget;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Throwable;
use Vaulter\Database\WaitForLsn;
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

    public function __construct(
        private SheetTenantTransactions $transactions,
        private DocumentsManager $documents,
        private ReadCellProjection $projections,
        private ?DatabaseManager $database = null,
        private ?RedisFactory $redis = null,
        private ?WaitForLsn $wait = null,
    ) {}

    public function read(SheetScope $scope, SheetTarget $target, SheetRangeDto $selection): SheetProjectionResultDto
    {
        $bounds = ReadCellProjection::bounds($selection->range);
        if ($bounds === null) {
            throw new SpreadsheetProblem('invalid_command', 422);
        }
        $scopeContext = FilesSheetScope::context($scope);
        $driveContext = FilesSheetTarget::drive($target);
        $node = $target->nodeId();

        [$standby, $expectRecovery] = $this->standbyConnection($scopeContext);
        $work = function (Connection $db) use ($driveContext, $node, $selection, $bounds, $expectRecovery): SheetProjectionResultDto {
            if ($db->scalar('SELECT pg_catalog.pg_is_in_recovery()', [], false) !== $expectRecovery) {
                throw new SpreadsheetProblem('projection_unavailable', 503);
            }
            $document = $this->authorize($driveContext, $node);
            $head = $this->projections->ready($document) ?? throw new SpreadsheetProblem('projection_pending', 409);
            $ranges = $this->projections->ranges($head, $selection->sheet, [$selection->range => $bounds], $selection->limit);
            if ($this->authorize($driveContext, $node) !== $document || ($this->projections->ready($document)['id'] ?? null) !== $head['id']) {
                throw new SpreadsheetProblem('projection_pending', 409);
            }
            $marker = $head['marker'];

            return new SheetProjectionResultDto(
                $marker->generation,
                $marker->position,
                $marker->sha256,
                ReadWorkbookRange::selectFields($ranges, $selection->fields),
            );
        };

        try {
            return $standby !== null
                ? $this->transactions->runOn($standby, $scopeContext, $work)
                : $this->transactions->run($scopeContext, $work);
        } catch (WorkbookProblem $problem) {
            throw new SpreadsheetProblem($problem->problem, $problem->status, $problem->detail);
        }
    }

    /** @return array{?Connection, bool} */
    private function standbyConnection(ScopeContext $scope): array
    {
        if ($this->database === null || $this->redis === null || $this->wait === null
            || $scope->scopeId === null || $scope->actorId === null) {
            return [null, false];
        }
        $primary = $this->database->connection('pgsql');
        if ($primary->transactionLevel() !== 0) {
            return [null, false];
        }
        try {
            $standby = $this->database->connection(self::REPLICA);
            if ($standby->transactionLevel() !== 0 || $standby->getDriverName() !== 'pgsql') {
                return [null, false];
            }
            $lsn = $this->redis->connection()->get('flexcrm:acl_lsn:'.$scope->scopeId.':'.$scope->actorId);
            if (!$this->validLsn($lsn) || $standby->scalar('SELECT pg_catalog.pg_is_in_recovery()', [], false) !== true) {
                return [null, false];
            }
            $current = $primary->scalar('SELECT pg_catalog.pg_current_wal_insert_lsn()::text', [], false);
            if (!$this->validLsn($current) || self::compareLsn($current, $lsn) < 0) {
                return [null, false];
            }
            if ($this->wait->wait($standby, $current, 200)) {
                return [$standby, true];
            }
        } catch (Throwable) {
            // Fall back to primary when dedicated ACL replica is absent or unavailable.
        }

        return [null, false];
    }

    private function validLsn(mixed $lsn): bool
    {
        return is_string($lsn) && preg_match('~\A[0-9A-Fa-f]{1,8}/[0-9A-Fa-f]{1,8}\z~', $lsn) === 1;
    }

    private static function compareLsn(string $left, string $right): int
    {
        [$lh, $ll] = explode('/', $left);
        [$rh, $rl] = explode('/', $right);

        return [hexdec($lh), hexdec($ll)] <=> [hexdec($rh), hexdec($rl)];
    }

    private function authorize(DriveContext $context, string $node): string
    {
        try {
            // Metadata checks Ability::View through Vaulter's online AccessResolver.
            $document = $this->documents->forContext($context)->metadata($node);
        } catch (NodeNotFoundException|NotADocumentException|PermissionDeniedException|ProfileRestrictionException) {
            throw new SpreadsheetProblem('forbidden', 403);
        }
        if ($document->type !== SpreadsheetDocumentType::KEY) {
            throw new SpreadsheetProblem('forbidden', 403);
        }

        return $document->documentId;
    }
}
