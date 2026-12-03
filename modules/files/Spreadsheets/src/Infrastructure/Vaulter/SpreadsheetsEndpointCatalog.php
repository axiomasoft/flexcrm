<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexCrm\Modules\Spreadsheets\Application\Actions\CommitSheetCommandsAction;
use FlexCrm\Modules\Spreadsheets\Application\Actions\IssueSheetCollabTokenAction;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\CommitSheetCommandsInput;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\GetSheetProjectionInput;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\IssueSheetCollabTokenInput;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetExecutionScope;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetPayloadOutput;
use FlexCrm\Modules\Spreadsheets\Application\Queries\GetSheetProjectionQuery;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\SheetScopeContext;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Http\Support\NodeRequestContext;
use Vaulter\Sheets\Data\WorkbookProblem;

final class SpreadsheetsEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        $specs = [
            ['method' => 'GET', 'path' => '{node}/projection', 'handler' => GetSheetProjectionQuery::class, 'input' => GetSheetProjectionInput::class, 'operation_id' => 'files.sheets.projection', 'route_name' => 'files.sheets.projection'],
            ['method' => 'POST', 'path' => '{node}/commands', 'handler' => CommitSheetCommandsAction::class, 'input' => CommitSheetCommandsInput::class, 'operation_id' => 'files.sheets.commands', 'route_name' => 'files.sheets.commands', 'reject_floats' => false],
            ['method' => 'POST', 'path' => '{node}/collab-token', 'handler' => IssueSheetCollabTokenAction::class, 'input' => IssueSheetCollabTokenInput::class, 'operation_id' => 'files.sheets.collab_token', 'success_status' => 201, 'route_name' => 'files.sheets.collab-token'],
        ];

        $contextFactory = static function (Request $request) use ($app): OperationContext {
            $app->make(IdleTransaction::class)->assertIdle();
            $node = (string) ($request->route('node') ?? '');
            $scope = SheetScopeContext::resolve($request);
            $app->make(TariffEntitlementRestriction::class)->requireFeature($scope->accountId);
            if (!Str::isUuid($node) || $node !== strtolower($node)) {
                throw SpreadsheetsProblems::fromCode('forbidden', 403);
            }
            $context = $app->make(SheetTenantTransactions::class)->run(
                $scope,
                static fn () => $app->make(NodeRequestContext::class)->resolve($request, $node),
            );
            $app->instance(SheetExecutionScope::class, new SheetExecutionScope(
                $scope,
                $context,
                $request->header('If-Match'),
            ));

            $key = $request->header('Idempotency-Key');
            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new OperationContext(
                accountId: UuidV7::fromString($scope->accountId),
                activeCompanyId: UuidV7::fromString($scope->scopeId ?? (string) $zero),
                companyMode: 'company',
                visibleCompanyIds: [],
                actorUserId: UuidV7::fromString($scope->actorId ?? (string) $zero),
                activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString($scope->activeRoleId) : null,
                orgScopeLtree: null,
                licensedAppSlots: [],
                policyEpoch: 1,
                operationId: $zero,
                idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                traceparent: (string) $request->header('traceparent', '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'),
                deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
                channel: 'rest',
            );
        };

        $errorMapper = static function (Throwable $error, Request $request): ?Response {
            $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
            if ($error instanceof NodeNotFoundException || $error instanceof PermissionDeniedException) {
                return $projector->toRestResponse(
                    SpreadsheetsProblems::fromCode('forbidden', 403),
                    bin2hex(random_bytes(16)),
                    $request->getPathInfo(),
                );
            }
            if ($error instanceof DomainProblem) {
                return $projector->toRestResponse($error, bin2hex(random_bytes(16)), $request->getPathInfo());
            }
            if ($error instanceof WorkbookProblem) {
                return $projector->toRestResponse(
                    SpreadsheetsProblems::fromCode($error->problem, $error->status, $error->detail),
                    bin2hex(random_bytes(16)),
                    $request->getPathInfo(),
                );
            }

            return null;
        };

        $responder = static function (mixed $output, Request $request, array $spec): Response {
            $payload = $output instanceof SheetPayloadOutput ? $output->payload : (array) $output;
            if ($spec['operation_id'] === 'files.sheets.commands') {
                if (($payload['state'] ?? null) === 'rejected') {
                    return new JsonResponse($payload['error'], (int) $payload['error']['status'], ['Cache-Control' => 'no-store']);
                }

                return new JsonResponse(['data' => $payload], ($payload['state'] ?? null) === 'running' ? 202 : 200, ['Cache-Control' => 'no-store']);
            }

            return new JsonResponse($payload, (int) ($spec['success_status'] ?? 200), ['Cache-Control' => 'no-store']);
        };

        $router->group(['prefix' => 'api/v1/sheets', 'middleware' => ['api', 'auth']], static function (Router $group) use ($app, $specs, $contextFactory, $errorMapper, $responder): void {
            OperationRouteRegistrar::registerRoutes($group, $app, $specs, $contextFactory, $errorMapper, $responder);
        });
    }
}
