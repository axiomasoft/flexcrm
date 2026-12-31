<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Providers;

use FlexCMS\Runtime\Http\OperationRouteRegistrar;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\Collab\Application\Actions\AddDocumentCommentAction;
use FlexCrm\Modules\Collab\Application\Actions\ArchiveDocumentCommentAction;
use FlexCrm\Modules\Collab\Application\Actions\DecideDocumentSuggestionAction;
use FlexCrm\Modules\Collab\Application\Actions\IssueCollaborationTokenAction;
use FlexCrm\Modules\Collab\Application\Actions\PinDocumentRevisionAction;
use FlexCrm\Modules\Collab\Application\Actions\ProposeDocumentEditAction;
use FlexCrm\Modules\Collab\Application\Actions\QueueDocxExchangeAction;
use FlexCrm\Modules\Collab\Application\Actions\ResolveDocumentCommentAction;
use FlexCrm\Modules\Collab\Application\Actions\ReadRevisionStateAction;
use FlexCrm\Modules\Collab\Application\Dtos\ReadDocumentHistoryEditsInput;
use FlexCrm\Modules\Collab\Application\Dtos\ReadRevisionStateInput;
use FlexCrm\Modules\Collab\Application\Actions\UnpinDocumentRevisionAction;
use FlexCrm\Modules\Collab\Application\Dtos\AddDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Dtos\ArchiveDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\DecideDocumentSuggestionInput;
use FlexCrm\Modules\Collab\Application\Dtos\GetDocxJobInput;
use FlexCrm\Modules\Collab\Application\Dtos\IssueCollaborationTokenInput;
use FlexCrm\Modules\Collab\Application\Dtos\ListDocumentCommentsInput;
use FlexCrm\Modules\Collab\Application\Dtos\ListDocumentSuggestionsInput;
use FlexCrm\Modules\Collab\Application\Dtos\ListRevisionPinsInput;
use FlexCrm\Modules\Collab\Application\Dtos\PinDocumentRevisionInput;
use FlexCrm\Modules\Collab\Application\Dtos\ProposeDocumentEditInput;
use FlexCrm\Modules\Collab\Application\Dtos\QueueDocxExchangeInput;
use FlexCrm\Modules\Collab\Application\Dtos\ResolveDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Dtos\UnpinDocumentRevisionInput;
use FlexCrm\Modules\Collab\Application\Queries\GetDocxJobQuery;
use FlexCrm\Modules\Collab\Application\Queries\ListDocumentCommentsQuery;
use FlexCrm\Modules\Collab\Application\Queries\ListDocumentSuggestionsQuery;
use FlexCrm\Modules\Collab\Application\Queries\ListRevisionPinsQuery;
use FlexCrm\Modules\Collab\Application\Queries\ReadDocumentHistoryEditsQuery;
use FlexCrm\Modules\Collab\Presentation\Http\DocumentAiChatController;
use FlexCrm\Modules\Collab\Presentation\Streaming\DocxStreamingRoutes;
use FlexCrm\Modules\Collab\Presentation\Streaming\DownloadSceneExportController;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

final class EditorProEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        DocxStreamingRoutes::register($router);

        $specs = [
            ['method' => 'GET', 'path' => 'revision-state', 'handler' => ReadRevisionStateAction::class, 'input' => ReadRevisionStateInput::class, 'operation_id' => 'files.docs.revision_state', 'route_name' => 'revision-state'],
            ['method' => 'GET', 'path' => 'history-edits', 'handler' => ReadDocumentHistoryEditsQuery::class, 'input' => ReadDocumentHistoryEditsInput::class, 'operation_id' => 'files.docs.history_edits', 'route_name' => 'history-edits'],
            ['method' => 'POST', 'path' => 'docx/export', 'handler' => QueueDocxExchangeAction::class, 'input' => QueueDocxExchangeInput::class, 'operation_id' => 'collab.docx.export', 'success_status' => 202, 'route_name' => 'docx.export'],
            ['method' => 'GET', 'path' => 'docx/jobs/{job}', 'handler' => GetDocxJobQuery::class, 'input' => GetDocxJobInput::class, 'operation_id' => 'collab.docx.status', 'where_uuid' => ['job'], 'route_name' => 'docx.status'],
            ['method' => 'GET', 'path' => 'comments', 'handler' => ListDocumentCommentsQuery::class, 'input' => ListDocumentCommentsInput::class, 'operation_id' => 'collab.comments.index', 'route_name' => 'comments.index'],
            ['method' => 'POST', 'path' => 'comments', 'handler' => AddDocumentCommentAction::class, 'input' => AddDocumentCommentInput::class, 'operation_id' => 'collab.comments.store', 'success_status' => 201, 'route_name' => 'comments.store'],
            ['method' => 'PUT', 'path' => 'comments/{comment}/archival', 'handler' => ArchiveDocumentCommentAction::class, 'input' => ArchiveDocumentCommentInput::class, 'operation_id' => 'collab.comments.archive', 'where_uuid' => ['comment'], 'route_name' => 'comments.archive'],
            ['method' => 'PUT', 'path' => 'comments/{comment}/resolution', 'handler' => ResolveDocumentCommentAction::class, 'input' => ResolveDocumentCommentInput::class, 'operation_id' => 'collab.comments.resolve', 'where_uuid' => ['comment'], 'route_name' => 'comments.resolve'],
            ['method' => 'GET', 'path' => 'suggestions', 'handler' => ListDocumentSuggestionsQuery::class, 'input' => ListDocumentSuggestionsInput::class, 'operation_id' => 'collab.suggestions.index', 'route_name' => 'suggestions.index'],
            ['method' => 'POST', 'path' => 'suggestions', 'handler' => ProposeDocumentEditAction::class, 'input' => ProposeDocumentEditInput::class, 'operation_id' => 'collab.suggestions.store', 'success_status' => 201, 'from_route' => ['id' => 'documentId'], 'route_name' => 'suggestions.store'],
            ['method' => 'POST', 'path' => 'suggestions/{suggestion}/accept', 'handler' => DecideDocumentSuggestionAction::class, 'input' => DecideDocumentSuggestionInput::class, 'operation_id' => 'collab.suggestions.decide', 'where_uuid' => ['suggestion'], 'route_name' => 'suggestions.accept'],
            ['method' => 'POST', 'path' => 'suggestions/{suggestion}/reject', 'handler' => DecideDocumentSuggestionAction::class, 'input' => DecideDocumentSuggestionInput::class, 'operation_id' => 'collab.suggestions.decide', 'where_uuid' => ['suggestion'], 'route_name' => 'suggestions.reject'],
            ['method' => 'GET', 'path' => 'revision-pins', 'handler' => ListRevisionPinsQuery::class, 'input' => ListRevisionPinsInput::class, 'operation_id' => 'collab.pins.index', 'route_name' => 'pins.index'],
            ['method' => 'PUT', 'path' => 'revision-pins/{revision}', 'handler' => PinDocumentRevisionAction::class, 'input' => PinDocumentRevisionInput::class, 'operation_id' => 'collab.pins.store', 'success_status' => 201, 'where_uuid' => ['revision'], 'route_name' => 'pins.store'],
            ['method' => 'DELETE', 'path' => 'revision-pins/{revision}', 'handler' => UnpinDocumentRevisionAction::class, 'input' => UnpinDocumentRevisionInput::class, 'operation_id' => 'collab.pins.destroy', 'success_status' => 204, 'where_uuid' => ['revision'], 'route_name' => 'pins.destroy'],
        ];

        $contextFactory = self::contextFactory($app);
        $responder = self::responder();

        $router->prefix('api/v1/docs/{id}')->name('files.editor-pro.')
            ->middleware(['api', 'auth', RequireFilesScope::class])
            ->where(['id' => '[0-9a-f-]{36}'])
            ->group(static function (Router $group) use ($app, $specs, $contextFactory, $responder): void {
                $group->get('export', DownloadSceneExportController::class)->name('scenes.export');
                $group->prefix('ai')->name('ai.')->where(['session' => '[0-9a-f-]{36}', 'rule' => '[0-9a-f-]{36}'])->group(static function (Router $ai): void {
                    $ai->get('providers', [DocumentAiChatController::class, 'providers'])->name('providers');
                    $ai->get('sessions', [DocumentAiChatController::class, 'index'])->name('sessions.index');
                    $ai->post('sessions', [DocumentAiChatController::class, 'open'])->name('sessions.open');
                    $ai->get('sessions/{session}', [DocumentAiChatController::class, 'show'])->name('sessions.show');
                    $ai->patch('sessions/{session}', [DocumentAiChatController::class, 'update'])->name('sessions.update');
                    $ai->delete('sessions/{session}', [DocumentAiChatController::class, 'destroy'])->name('sessions.destroy');
                    $ai->post('sessions/{session}/archive', [DocumentAiChatController::class, 'archive'])->name('sessions.archive');
                    $ai->post('sessions/{session}/unarchive', [DocumentAiChatController::class, 'unarchive'])->name('sessions.unarchive');
                    $ai->get('sessions/{session}/rules', [DocumentAiChatController::class, 'rulesIndex'])->name('rules.index');
                    $ai->post('sessions/{session}/rules', [DocumentAiChatController::class, 'rulesStore'])->name('rules.store');
                    $ai->patch('sessions/{session}/rules/{rule}', [DocumentAiChatController::class, 'rulesUpdate'])->name('rules.update');
                    $ai->delete('sessions/{session}/rules/{rule}', [DocumentAiChatController::class, 'rulesDestroy'])->name('rules.destroy');
                    $ai->post('sessions/{session}/messages', [DocumentAiChatController::class, 'postMessage'])->name('messages.store');
                    $ai->post('sessions/{session}/proposals/{proposal}/confirm', [DocumentAiChatController::class, 'confirmProposal'])->name('proposals.confirm');
                    $ai->post('sessions/{session}/proposals/{proposal}/reject', [DocumentAiChatController::class, 'rejectProposal'])->name('proposals.reject');
                });
                OperationRouteRegistrar::registerRoutes($group, $app, $specs, $contextFactory, null, $responder);
            });
    }

    public static function registerCollabTokenRoute(Router $router, Application $app): void
    {
        $specs = [
            ['method' => 'POST', 'path' => '/api/v1/docs/{id}/collab-token', 'handler' => IssueCollaborationTokenAction::class, 'input' => IssueCollaborationTokenInput::class, 'operation_id' => 'collab.session.issue_token', 'success_status' => 201, 'middleware' => ['api', 'auth', RequireFilesScope::class], 'route_name' => 'files.collaboration.token'],
        ];

        OperationRouteRegistrar::registerRoutes($router, $app, $specs, self::contextFactory($app), null, self::responder());
    }

    /**
     * @return \Closure(Request, array<string, mixed>): OperationContext
     */
    private static function contextFactory(Application $app): \Closure
    {
        return static function (Request $request) use ($app): OperationContext {
            [$scope, $actor] = RequireFilesScope::resolve($request);
            $routeName = $request->route()?->getName();
            $app->instance(CollabExecutionScope::class, new CollabExecutionScope(
                $scope,
                $actor,
                is_string($routeName) ? $routeName : null,
            ));

            $key = $request->header('Idempotency-Key');
            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new OperationContext(
                appId: 'files',
                accountId: UuidV7::fromString($scope->accountId),
                activeScopeId: UuidV7::fromString($scope->scopeId ?? (string) $zero),
                scopeMode: 'company',
                visibleScopeIds: $scope->visibleScopeIds !== [] ? $scope->visibleScopeIds : [$scope->scopeId ?? (string) $zero],
                actorId: UuidV7::fromString($scope->actorId ?? (string) $zero),
                activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString($scope->activeRoleId) : null,
                scopePath: null,
                licensedAppSlots: $actor instanceof FilesDrivePrincipal && $actor->seatPoolEpoch !== null ? ['plan:base'] : [],
                policyEpoch: $actor instanceof FilesDrivePrincipal ? $actor->versions['policy_epoch'] : (int) ($scope->extensionGucs['flexcrm.policy_epoch'] ?? 1),
                operationId: $zero,
                idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                traceparent: (string) $request->header('traceparent', '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'),
                deadline: (int) hrtime(true) + 5_000_000_000,
                channel: 'rest',
            );
        };
    }

    /**
     * @return \Closure(mixed, Request, array<string, mixed>): Response
     */
    private static function responder(): \Closure
    {
        return static function (mixed $output, Request $request, array $spec): Response {
            if ($output instanceof CollabPayloadOutput) {
                $status = $output->statusCode !== 200 ? $output->statusCode : (int) ($spec['success_status'] ?? 200);
                if ($status === 204) {
                    return new Response('', 204, $output->headers + ['Cache-Control' => 'no-store']);
                }

                return new JsonResponse($output->payload, $status, $output->headers + ['Cache-Control' => 'no-store']);
            }

            $status = (int) ($spec['success_status'] ?? 200);
            if ($status === 204) {
                return new Response('', 204, ['Cache-Control' => 'no-store']);
            }

            return new JsonResponse($output, $status, ['Cache-Control' => 'no-store']);
        };
    }
}
