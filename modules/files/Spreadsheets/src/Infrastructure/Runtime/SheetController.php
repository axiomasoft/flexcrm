<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Application\Command\Actions\CommitSheetCommandAction;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionReaderPort;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetRangeDto;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandParserPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJsonPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetTarget;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Http\Support\NodeRequestContext;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;

final readonly class SheetController
{
    public function __construct(
        private SheetProjectionReaderPort $projections,
        private CommitSheetCommandAction $commands,
        private WorkbookRoomSession $rooms,
        private SheetsRoomCredentials $credentials,
        private CanonicalJsonPort $jcs,
        private SheetCommandParserPort $parser,
        private NodeRequestContext $contexts,
        private TariffEntitlementRestriction $tariffs,
        private SheetTenantTransactions $transactions,
        private IdleTransactionPort $idle,
    ) {}

    public function projection(Request $request, string $node): JsonResponse
    {
        return $this->respond($request, $node, function (ScopeContext $scope, DriveContext $context) use ($request, $node): JsonResponse {
            $sheet = $request->query('sheet_id');
            $range = $request->query('range');
            $limit = filter_var($request->query('limit', 1_000), FILTER_VALIDATE_INT);
            if (!is_string($sheet) || !is_string($range) || $limit === false) {
                throw new SpreadsheetProblem('invalid_command', 422);
            }
            try {
                $selection = new SheetRangeDto($sheet, $range, $limit);
            } catch (InvalidArgumentException) {
                throw new SpreadsheetProblem('invalid_command', 422);
            }

            $result = $this->projections->read(
                new FilesSheetScope($scope),
                new FilesSheetTarget($context, $node),
                $selection,
            );

            return self::json(['data' => [
                'marker' => new WorkbookMarker($result->generation, $result->position, $result->contentHash),
                'ranges' => $result->ranges,
            ]]);
        });
    }

    public function commit(Request $request, string $node): JsonResponse
    {
        return $this->respond($request, $node, function (ScopeContext $scope, DriveContext $context) use ($request, $node): JsonResponse {
            $input = SheetCommandInput::parse($request->getContent(), $request->header('If-Match'), $this->jcs, $this->parser);
            $result = $this->commands->execute(new FilesSheetScope($scope), new FilesSheetTarget($context, $node), $input);
            if ($result['state'] === 'rejected') {
                return self::json($result['error'], $result['error']['status']);
            }

            return self::json(['data' => $result], $result['state'] === 'running' ? 202 : 200);
        });
    }

    public function token(Request $request, string $node): JsonResponse
    {
        return $this->respond($request, $node, function (ScopeContext $scope, DriveContext $context) use ($node): JsonResponse {
            $session = $this->transactions->run($scope, function (Connection $db) use ($context, $node) {
                if ($db->getDriverName() === 'pgsql') {
                    $db->selectOne('SELECT files.collab_register_tariff_company()', [], false);
                }

                return $this->rooms->issue($context, $node);
            });
            $this->tariffs->requireFeature($scope->accountId);
            $payload = $session->toArray();
            if (is_string($payload['token'] ?? null)) {
                $payload['token'] = $this->credentials->bindScope($payload['token'], $scope);
            }

            return self::json(['data' => $payload], 201);
        });
    }

    /** @param Closure(ScopeContext, DriveContext): JsonResponse $action */
    private function respond(Request $request, string $node, Closure $action): JsonResponse
    {
        $this->idle->assertIdle();
        try {
            $scope = SheetRequestScope::resolve($request);
            $this->tariffs->requireFeature($scope->accountId);
            if (!Str::isUuid($node) || $node !== strtolower($node)) {
                throw new SpreadsheetProblem('forbidden', 403);
            }
            $context = $this->transactions->run($scope, fn () => $this->contexts->resolve($request, $node));

            return $action($scope, $context);
        } catch (NodeNotFoundException|PermissionDeniedException) {
            return self::json(['code' => 'forbidden'], 403);
        } catch (WorkbookProblem|SpreadsheetProblem $problem) {
            return self::json(['code' => $problem->problem, 'detail' => $problem->detail], $problem->status);
        }
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }
}
