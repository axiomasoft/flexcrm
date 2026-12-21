<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Presentation\Http;

use FlexChassis\Kernel\Identifiers\UuidV7 as OperationId;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexCrm\Modules\Boards\Application\Actions\MoveBoardCardAction;
use FlexCrm\Modules\Boards\Application\Actions\MoveBoardCardInput;
use FlexCrm\Modules\Boards\Application\Actions\PlanSprintAction;
use FlexCrm\Modules\Boards\Application\Actions\PlanSprintInput;
use FlexCrm\Modules\Boards\Application\Actions\RebalanceColumnWindowAction;
use FlexCrm\Modules\Boards\Application\Actions\RebalanceColumnWindowInput;
use FlexCrm\Modules\Boards\Application\Queries\GetBoardCardsInput;
use FlexCrm\Modules\Boards\Application\Queries\GetBoardCardsQuery;
use FlexCrm\Modules\Boards\Application\Queries\ListBoardsInput;
use FlexCrm\Modules\Boards\Application\Queries\ListBoardsQuery;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

final class BoardsEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        $readSpecs = [
            [
                'method' => 'GET',
                'path' => '',
                'handler' => ListBoardsQuery::class,
                'input' => ListBoardsInput::class,
                'operation_id' => 'boards.boards.list',
                'envelope_key' => 'data',
            ],
            [
                'method' => 'GET',
                'path' => '{boardId}/cards',
                'handler' => GetBoardCardsQuery::class,
                'input' => GetBoardCardsInput::class,
                'operation_id' => 'boards.cards.get',
                'envelope_key' => 'data',
                'where_uuid' => ['boardId'],
                'from_route' => ['boardId' => 'boardId'],
            ],
        ];

        $writeSpecs = [
            [
                'method' => 'POST',
                'path' => '{boardId}/cards/move',
                'handler' => MoveBoardCardAction::class,
                'input' => MoveBoardCardInput::class,
                'operation_id' => 'boards.cards.move',
                'envelope_key' => 'data',
                'where_uuid' => ['boardId'],
                'from_route' => ['boardId' => 'boardId'],
            ],
            [
                'method' => 'POST',
                'path' => '{boardId}/columns/rebalance',
                'handler' => RebalanceColumnWindowAction::class,
                'input' => RebalanceColumnWindowInput::class,
                'operation_id' => 'boards.columns.rebalance_window',
                'envelope_key' => 'data',
                'where_uuid' => ['boardId'],
                'from_route' => ['boardId' => 'boardId'],
            ],
            [
                'method' => 'POST',
                'path' => '{boardId}/sprints/plan',
                'handler' => PlanSprintAction::class,
                'input' => PlanSprintInput::class,
                'operation_id' => 'boards.sprints.plan',
                'envelope_key' => 'data',
                'where_uuid' => ['boardId'],
                'from_route' => ['boardId' => 'boardId'],
            ],
        ];

        $contextFactory = self::contextFactory();

        $router->prefix('api/v1/boards')
            ->middleware(['api'])
            ->group(static function (Router $group) use ($app, $readSpecs, $writeSpecs, $contextFactory): void {
                $group->middleware('throttle:api-read')->group(static function (Router $readGroup) use ($app, $readSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $readSpecs, $contextFactory);
                });
                $group->middleware('throttle:api-write')->group(static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($writeGroup, $app, $writeSpecs, $contextFactory);
                });
            });
    }

    /**
     * @return \Closure(Request, array<string, mixed>): OperationContext
     */
    private static function contextFactory(): \Closure
    {
        return static function (Request $request, array $spec): OperationContext {
            $key = $request->header('Idempotency-Key');
            $keys = $request->headers->all('Idempotency-Key');
            if ($request->isMethod('POST') && (count($keys) > 1 || ($keys !== [] && ! OperationContext::isValidIdempotencyKey($keys[0])))) {
                throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'Invalid idempotency key.');
            }

            $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            if ($proof instanceof AccessProof) {
                return new OperationContext(
                    accountId: UuidV7::fromString($proof->accountId()),
                    activeCompanyId: UuidV7::fromString($proof->companyId()),
                    companyMode: 'scoped',
                    visibleCompanyIds: [$proof->companyId()],
                    actorUserId: UuidV7::fromString($proof->actorId()),
                    activeRoleId: UuidV7::fromString($proof->roleId()),
                    orgScopeLtree: null,
                    licensedAppSlots: [],
                    policyEpoch: $proof->policyEpoch(),
                    operationId: UuidV7::fromString(OperationId::generate()),
                    idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                    traceparent: (string) $request->header('traceparent', '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01'),
                    deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
                    channel: 'rest',
                );
            }

            throw new DomainProblem(ProblemCategory::Authorization, 'boards.access_proof_missing', 'Missing verified access proof.');
        };
    }
}
