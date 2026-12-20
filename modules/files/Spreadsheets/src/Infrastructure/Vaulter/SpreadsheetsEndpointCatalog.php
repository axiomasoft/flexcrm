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
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Node;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionPublisher;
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
            $actor = $request->user();
            $read = $request->isMethod('GET');
            if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope
                || !$actor->can($read ? FilesDrivePrincipal::READ : FilesDrivePrincipal::WRITE)
                || (!$read && $actor->seatPoolEpoch === null)) {
                throw SpreadsheetsProblems::fromCode('forbidden', 403);
            }
            if ($request->routeIs('files.sheets.commands')
                && ($request->header('Idempotency-Key') !== $request->json('command_id')
                    || !is_string($request->json('command_id')) || $request->json('command_id') === ''
                    || array_diff(array_keys($request->json()->all()), ['command_id', 'expected_generation', 'policy', 'pv', 'commands']) !== [])) {
                throw SpreadsheetsProblems::fromCode('invalid_command', 422);
            }
            $drive = $app->make(ReadDrivePageRepository::class)->driveOf($actor, $node);
            $projects = $app->make(ReadProjectWriteScopeClient::class);
            $resolve = static function (Connection $db) use ($actor, $request, $app, $node, $drive, $scope, $read) {
                $actor->assertCurrent($db);
                $context = $app->make(NodeRequestContext::class)->resolve($request, $node);
                $target = new FilesSheetTarget($context, $node);
                if ($target->driveId() !== $drive || $target->tenantId() !== $scope->scopeId
                    || $target->actorType() !== 'org_user' || $target->actorId() !== $scope->actorId
                    || $app->make(DocumentsManager::class)->forContext($context)->metadata($node)->type !== SpreadsheetDocumentType::KEY) {
                    throw SpreadsheetsProblems::fromCode('forbidden', 403);
                }
                $model = Node::on('pgsql')->useWritePdo()->where('drive_id', $drive)->findOrFail($node);
                $app->make(OperationGuard::class)->authorize($context, $read ? Ability::View : Ability::Edit, $model);
                if ($read) {
                    $keys = ['global' => 'global', 'drive' => 'drive:'.$drive, 'node' => 'node:'.$node,
                        'subject' => 'subject:org_user:'.$scope->actorId];
                    $versions = $db->table('files.v_collaboration_permission_versions')->useWritePdo()
                        ->where('tenant_id', $scope->scopeId)->whereIn('scope_key', array_values($keys))->pluck('version', 'scope_key');
                    $request->attributes->set('sheet.pv', array_map(static fn (string $key): int => (int) ($versions[$key] ?? 0), $keys));
                }
                $actor->assertCurrent($db);

                return $context;
            };
            $context = $read ? $projects->read($scope, $drive, $resolve) : $projects->room($scope, $drive, $node, $resolve);
            $app->instance(SheetExecutionScope::class, new SheetExecutionScope(
                $scope,
                $context,
                $request->header('If-Match'),
            ));

            $request->attributes->set(SheetExecutionScope::class, $app->make(SheetExecutionScope::class));
            $key = $request->header('Idempotency-Key');
            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new OperationContext(
                accountId: UuidV7::fromString($scope->accountId),
                activeCompanyId: UuidV7::fromString($scope->scopeId ?? (string) $zero),
                companyMode: 'company',
                visibleCompanyIds: $scope->visibleScopeIds !== [] ? $scope->visibleScopeIds : [$scope->scopeId ?? (string) $zero],
                actorUserId: UuidV7::fromString($scope->actorId ?? (string) $zero),
                activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString($scope->activeRoleId) : null,
                orgScopeLtree: null,
                licensedAppSlots: $actor->seatPoolEpoch === null ? [] : ['plan:base'],
                policyEpoch: $actor->versions['policy_epoch'],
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

        $responder = static function (mixed $output, Request $request, array $spec) use ($app): Response {
            $payload = $output instanceof SheetPayloadOutput ? $output->payload : (array) $output;
            if ($spec['operation_id'] === 'files.sheets.projection') {
                $payload['data']['pv'] = $request->attributes->get('sheet.pv');
            }
            if ($spec['operation_id'] === 'files.sheets.commands') {
                if (($payload['state'] ?? null) === 'rejected') {
                    return new JsonResponse($payload['error'], (int) $payload['error']['status'], ['Cache-Control' => 'no-store']);
                }
                if (($payload['state'] ?? null) === 'committed' && isset($payload['marker'])) {
                    $exec = $request->attributes->get(SheetExecutionScope::class);
                    if ($exec instanceof SheetExecutionScope) {
                        $marker = $payload['marker'];
                        $generation = is_object($marker) ? $marker->generation : ($marker['generation'] ?? 0);
                        $position = is_object($marker) ? $marker->position : ($marker['position'] ?? 0);
                        try {
                            $app->make(VaulterSheetProjectionPublisher::class)->publish(
                                $exec->scope,
                                (string) $request->route('node'),
                                (int) $generation,
                                (int) $position,
                            );
                        } catch (Throwable $failure) {
                            report($failure);
                        }
                    }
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
