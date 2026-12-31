<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Providers;

use FlexCMS\Runtime\Http\OperationRouteRegistrar;
use FlexCrm\Modules\Workflows\Application\Actions\CancelSigningAttemptAction;
use FlexCrm\Modules\Workflows\Application\Actions\CancelSigningAttemptInput;
use FlexCrm\Modules\Workflows\Application\Actions\CancelWorkflowInstanceAction;
use FlexCrm\Modules\Workflows\Application\Actions\CreateSigningEnvelopeAction;
use FlexCrm\Modules\Workflows\Application\Actions\CreateWorkflowCatalogItemAction;
use FlexCrm\Modules\Workflows\Application\Actions\DecidePersonnelDraftAction;
use FlexCrm\Modules\Workflows\Application\Actions\DecidePersonnelDraftInput;
use FlexCrm\Modules\Workflows\Application\Actions\DecideWorkflowApprovalAction;
use FlexCrm\Modules\Workflows\Application\Actions\DelegateWorkflowApprovalAction;
use FlexCrm\Modules\Workflows\Application\Actions\DeleteWorkflowCatalogItemAction;
use FlexCrm\Modules\Workflows\Application\Actions\InstallWorkflowTemplateAction;
use FlexCrm\Modules\Workflows\Application\Actions\PreparePersonnelCaseAction;
use FlexCrm\Modules\Workflows\Application\Actions\PublishWorkflowDefinitionAction;
use FlexCrm\Modules\Workflows\Application\Actions\ReconcileSigningAttemptAction;
use FlexCrm\Modules\Workflows\Application\Actions\RecoverWorkflowIncidentAction;
use FlexCrm\Modules\Workflows\Application\Actions\RegisterSigningEnvelopeAction;
use FlexCrm\Modules\Workflows\Application\Actions\RegisterSigningEnvelopeInput;
use FlexCrm\Modules\Workflows\Application\Actions\SavePersonnelDraftAction;
use FlexCrm\Modules\Workflows\Application\Actions\SavePersonnelDraftInput;
use FlexCrm\Modules\Workflows\Application\Actions\SaveSigningProfileAction;
use FlexCrm\Modules\Workflows\Application\Actions\SaveSigningProfileInput;
use FlexCrm\Modules\Workflows\Application\Actions\SaveWorkflowDraftAction;
use FlexCrm\Modules\Workflows\Application\Actions\StartSigningAttemptAction;
use FlexCrm\Modules\Workflows\Application\Actions\StartSigningAttemptInput;
use FlexCrm\Modules\Workflows\Application\Actions\StartWorkflowInstanceAction;
use FlexCrm\Modules\Workflows\Application\Actions\StopPersonnelBatchAction;
use FlexCrm\Modules\Workflows\Application\Actions\StopPersonnelBatchInput;
use FlexCrm\Modules\Workflows\Application\Actions\UpdateWorkflowCatalogItemAction;
use FlexCrm\Modules\Workflows\Application\Dtos\CancelWorkflowInstanceInput;
use FlexCrm\Modules\Workflows\Application\Dtos\CreateSigningEnvelopeInput;
use FlexCrm\Modules\Workflows\Application\Dtos\CreateWorkflowCatalogItemInput;
use FlexCrm\Modules\Workflows\Application\Dtos\DecideWorkflowApprovalInput;
use FlexCrm\Modules\Workflows\Application\Dtos\DelegateWorkflowApprovalInput;
use FlexCrm\Modules\Workflows\Application\Dtos\DeleteWorkflowCatalogItemInput;
use FlexCrm\Modules\Workflows\Application\Dtos\GetWorkflowCatalogItemInput;
use FlexCrm\Modules\Workflows\Application\Dtos\GetWorkflowInstanceInput;
use FlexCrm\Modules\Workflows\Application\Dtos\InstallWorkflowTemplateInput;
use FlexCrm\Modules\Workflows\Application\Dtos\ListWorkflowApprovalsInput;
use FlexCrm\Modules\Workflows\Application\Dtos\ListWorkflowCatalogInput;
use FlexCrm\Modules\Workflows\Application\Dtos\ListWorkflowIncidentsInput;
use FlexCrm\Modules\Workflows\Application\Dtos\PersonnelCasePreviewInput;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\PublishWorkflowDefinitionInput;
use FlexCrm\Modules\Workflows\Application\Dtos\ReconcileSigningAttemptInput;
use FlexCrm\Modules\Workflows\Application\Dtos\RecoverWorkflowIncidentInput;
use FlexCrm\Modules\Workflows\Application\Dtos\SaveWorkflowDraftInput;
use FlexCrm\Modules\Workflows\Application\Dtos\StartWorkflowInstanceInput;
use FlexCrm\Modules\Workflows\Application\Dtos\UpdateWorkflowCatalogItemInput;
use FlexCrm\Modules\Workflows\Application\Queries\ExportSigningRegistryInput;
use FlexCrm\Modules\Workflows\Application\Queries\ExportSigningRegistryQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ListPersonnelCasesInput;
use FlexCrm\Modules\Workflows\Application\Queries\ListPersonnelCasesQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ListSigningProfilesInput;
use FlexCrm\Modules\Workflows\Application\Queries\ListSigningProfilesQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ReadPersonnelBatchInput;
use FlexCrm\Modules\Workflows\Application\Queries\ReadPersonnelBatchQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ReadPersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Queries\ReadPersonnelCaseQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ReadSigningAttemptInput;
use FlexCrm\Modules\Workflows\Application\Queries\ReadSigningAttemptQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ReadSigningEnvelopeInput;
use FlexCrm\Modules\Workflows\Application\Queries\ReadSigningEnvelopeQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ReadSigningRegistryInput;
use FlexCrm\Modules\Workflows\Application\Queries\ReadSigningRegistryQuery;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Http\WorkflowHttpBoundary;
use FlexCrm\Modules\Workflows\Infrastructure\Wire\SigningWireAdmission;
use FlexCrm\Modules\Workflows\Presentation\Wire\CheckSigningSafeAccessWireHandler;
use FlexCrm\Modules\Workflows\Presentation\Wire\ReceiveSimulatedSigningReceiptWireHandler;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

final class WorkflowEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        $catalogRegex = ['catalog' => '(?:definitions|drafts|templates)'];
        $writeCatalog = ['catalog' => '(?:definitions|templates)'];

        // Ensure co-located input DTOs are autoloadable before route registration reflects them.
        class_exists(ListSigningProfilesQuery::class);
        class_exists(SaveSigningProfileAction::class);
        class_exists(PreparePersonnelCaseInput::class);
        class_exists(SavePersonnelDraftAction::class);
        class_exists(DecidePersonnelDraftAction::class);
        class_exists(StopPersonnelBatchAction::class);
        class_exists(ReadPersonnelCaseQuery::class);
        class_exists(ListPersonnelCasesQuery::class);
        class_exists(ReadPersonnelBatchQuery::class);
        class_exists(ReadSigningEnvelopeQuery::class);
        class_exists(StartSigningAttemptAction::class);
        class_exists(ReadSigningAttemptQuery::class);
        class_exists(CancelSigningAttemptAction::class);
        class_exists(ReadSigningRegistryQuery::class);
        class_exists(ExportSigningRegistryQuery::class);
        class_exists(RegisterSigningEnvelopeAction::class);

        $readSpecs = [
            ['method' => 'GET', 'path' => 'approvals', 'handler' => \FlexCrm\Modules\Workflows\Application\Queries\ListWorkflowApprovalsQuery::class, 'input' => ListWorkflowApprovalsInput::class, 'operation_id' => 'workflows.approval.list', 'envelope_key' => 'data', 'route_name' => 'workflows.approval.list'],
            ['method' => 'GET', 'path' => 'incidents', 'handler' => \FlexCrm\Modules\Workflows\Application\Queries\ListWorkflowIncidentsQuery::class, 'input' => ListWorkflowIncidentsInput::class, 'operation_id' => 'workflows.incident.list', 'envelope_key' => 'data', 'route_name' => 'workflows.incident.list'],
            ['method' => 'GET', 'path' => 'instances/{id}', 'handler' => \FlexCrm\Modules\Workflows\Application\Queries\GetWorkflowInstanceQuery::class, 'input' => GetWorkflowInstanceInput::class, 'operation_id' => 'workflows.instance.get', 'envelope_key' => 'data', 'where_uuid' => ['id'], 'route_name' => 'workflows.instance.get'],
            ['method' => 'GET', 'path' => '{catalog}', 'handler' => \FlexCrm\Modules\Workflows\Application\Queries\ListWorkflowCatalogQuery::class, 'input' => ListWorkflowCatalogInput::class, 'operation_id' => 'workflows.catalog.list', 'envelope_key' => 'data', 'where' => $catalogRegex, 'route_name' => 'workflows.catalog.list'],
            ['method' => 'GET', 'path' => '{catalog}/{id}', 'handler' => \FlexCrm\Modules\Workflows\Application\Queries\GetWorkflowCatalogItemQuery::class, 'input' => GetWorkflowCatalogItemInput::class, 'operation_id' => 'workflows.catalog.get', 'envelope_key' => 'data', 'where' => $catalogRegex, 'where_uuid' => ['id'], 'route_name' => 'workflows.catalog.get'],
        ];
        $signingReadSpecs = [
            ['method' => 'GET', 'path' => 'signing/profiles', 'handler' => ListSigningProfilesQuery::class, 'input' => ListSigningProfilesInput::class, 'operation_id' => 'workflows.signing.profiles.list', 'route_name' => 'workflows.signing.profiles.list'],
            ['method' => 'GET', 'path' => 'signing/envelopes', 'handler' => ReadSigningRegistryQuery::class, 'input' => ReadSigningRegistryInput::class, 'operation_id' => 'workflows.signing.envelopes.list', 'route_name' => 'workflows.signing.envelopes.list'],
            ['method' => 'GET', 'path' => 'signing/envelopes/{id}', 'handler' => ReadSigningEnvelopeQuery::class, 'input' => ReadSigningEnvelopeInput::class, 'operation_id' => 'workflows.signing.envelopes.read', 'where_uuid' => ['id'], 'route_name' => 'workflows.signing.envelopes.read'],
            ['method' => 'GET', 'path' => 'signing/attempts/{attempt}', 'handler' => ReadSigningAttemptQuery::class, 'input' => ReadSigningAttemptInput::class, 'operation_id' => 'workflows.signing.attempts.read', 'where_uuid' => ['attempt'], 'route_name' => 'workflows.signing.attempts.read'],
            ['method' => 'GET', 'path' => 'signing/personnel-cases', 'handler' => ListPersonnelCasesQuery::class, 'input' => ListPersonnelCasesInput::class, 'operation_id' => 'workflows.signing.personnel.list', 'route_name' => 'workflows.signing.personnel.list'],
            ['method' => 'GET', 'path' => 'signing/personnel-cases/{id}', 'handler' => ReadPersonnelCaseQuery::class, 'input' => ReadPersonnelCaseInput::class, 'operation_id' => 'workflows.signing.personnel.read', 'where_uuid' => ['id'], 'route_name' => 'workflows.signing.personnel.read'],
            ['method' => 'GET', 'path' => 'signing/personnel-batches/{batch}', 'handler' => ReadPersonnelBatchQuery::class, 'input' => ReadPersonnelBatchInput::class, 'operation_id' => 'workflows.signing.personnel.batch_status', 'where_uuid' => ['batch'], 'route_name' => 'workflows.signing.personnel.batch_status'],
        ];
        $signingExportSpecs = [
            ['method' => 'GET', 'path' => 'signing/registry/export', 'handler' => ExportSigningRegistryQuery::class, 'input' => ExportSigningRegistryInput::class, 'operation_id' => 'workflows.signing.registry.export', 'route_name' => 'workflows.signing.registry.export'],
        ];
        $noStoreResponder = static fn (mixed $output, Request $request, array $spec): \Symfony\Component\HttpFoundation\Response =>
            new \Illuminate\Http\JsonResponse($output, (int) ($spec['success_status'] ?? 200), ['Cache-Control' => 'no-store']);
        $csvNoStoreResponder = static function (mixed $output): \Symfony\Component\HttpFoundation\Response {
            $csv = is_array($output) && isset($output['csv']) ? (string) $output['csv'] : '';
            return new \Symfony\Component\HttpFoundation\Response($csv, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Cache-Control' => 'no-store',
            ]);
        };

        $writeSpecs = [
            ['method' => 'POST', 'path' => '{catalog}', 'handler' => CreateWorkflowCatalogItemAction::class, 'input' => CreateWorkflowCatalogItemInput::class, 'operation_id' => 'workflows.catalog.create', 'success_status' => 201, 'envelope_key' => 'data', 'where' => $writeCatalog, 'route_name' => 'workflows.catalog.create'],
            ['method' => 'PATCH', 'path' => '{catalog}/{id}', 'handler' => UpdateWorkflowCatalogItemAction::class, 'input' => UpdateWorkflowCatalogItemInput::class, 'operation_id' => 'workflows.catalog.update', 'envelope_key' => 'data', 'where' => $writeCatalog, 'where_uuid' => ['id'], 'route_name' => 'workflows.catalog.update'],
            ['method' => 'DELETE', 'path' => '{catalog}/{id}', 'handler' => DeleteWorkflowCatalogItemAction::class, 'input' => DeleteWorkflowCatalogItemInput::class, 'operation_id' => 'workflows.catalog.delete', 'success_status' => 204, 'where' => $catalogRegex, 'where_uuid' => ['id'], 'route_name' => 'workflows.catalog.delete'],
            ['method' => 'PUT', 'path' => 'drafts/{id}', 'handler' => SaveWorkflowDraftAction::class, 'input' => SaveWorkflowDraftInput::class, 'operation_id' => 'workflows.draft.save', 'envelope_key' => 'data', 'where_uuid' => ['id'], 'route_name' => 'workflows.draft.save'],
            ['method' => 'POST', 'path' => 'templates/{id}/install', 'handler' => InstallWorkflowTemplateAction::class, 'input' => InstallWorkflowTemplateInput::class, 'operation_id' => 'workflows.template.install', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id'], 'route_name' => 'workflows.template.install'],
            ['method' => 'POST', 'path' => 'definitions/{id}/publish', 'handler' => PublishWorkflowDefinitionAction::class, 'input' => PublishWorkflowDefinitionInput::class, 'operation_id' => 'workflows.definition.publish', 'envelope_key' => 'data', 'where_uuid' => ['id'], 'route_name' => 'workflows.definition.publish'],
            ['method' => 'POST', 'path' => 'definitions/{id}/start', 'handler' => StartWorkflowInstanceAction::class, 'input' => StartWorkflowInstanceInput::class, 'operation_id' => 'workflows.instance.start', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id'], 'route_name' => 'workflows.instance.start'],
            ['method' => 'POST', 'path' => 'instances/{id}/cancel', 'handler' => CancelWorkflowInstanceAction::class, 'input' => CancelWorkflowInstanceInput::class, 'operation_id' => 'workflows.instance.cancel', 'envelope_key' => 'data', 'where_uuid' => ['id'], 'route_name' => 'workflows.instance.cancel'],
            ['method' => 'POST', 'path' => 'approvals/{id}/delegate', 'handler' => DelegateWorkflowApprovalAction::class, 'input' => DelegateWorkflowApprovalInput::class, 'operation_id' => 'workflows.approval.delegate', 'envelope_key' => 'data', 'where_uuid' => ['id'], 'route_name' => 'workflows.approval.delegate'],
            ['method' => 'POST', 'path' => 'approvals/{id}/{decision}', 'handler' => DecideWorkflowApprovalAction::class, 'input' => DecideWorkflowApprovalInput::class, 'operation_id' => 'workflows.approval.decide', 'envelope_key' => 'data', 'where_uuid' => ['id'], 'where' => ['decision' => '(?:approve|reject)'], 'route_name' => 'workflows.approval.decide'],
            ['method' => 'POST', 'path' => 'incidents/{id}/{command}', 'handler' => RecoverWorkflowIncidentAction::class, 'input' => RecoverWorkflowIncidentInput::class, 'operation_id' => 'workflows.incident.recover', 'envelope_key' => 'data', 'where_uuid' => ['id'], 'where' => ['command' => '(?:retry|skip|cancel)'], 'route_name' => 'workflows.incident.recover'],
            ['method' => 'POST', 'path' => 'signing/envelopes', 'handler' => CreateSigningEnvelopeAction::class, 'input' => CreateSigningEnvelopeInput::class, 'operation_id' => 'workflows.signing.envelopes.create', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 201, 'route_name' => 'workflows.signing.envelopes.create'],
            ['method' => 'POST', 'path' => 'signing/envelopes/{id}/register', 'handler' => RegisterSigningEnvelopeAction::class, 'input' => RegisterSigningEnvelopeInput::class, 'operation_id' => 'workflows.signing.registry.register', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 200, 'where_uuid' => ['id'], 'route_name' => 'workflows.signing.registry.register'],
            ['method' => 'POST', 'path' => 'signing/envelopes/{id}/attempts', 'handler' => StartSigningAttemptAction::class, 'input' => StartSigningAttemptInput::class, 'operation_id' => 'workflows.signing.attempts.start', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 202, 'where_uuid' => ['id'], 'route_name' => 'workflows.signing.attempts.start'],
            ['method' => 'POST', 'path' => 'signing/attempts/{attempt}/cancel', 'handler' => CancelSigningAttemptAction::class, 'input' => CancelSigningAttemptInput::class, 'operation_id' => 'workflows.signing.attempts.cancel', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 202, 'where_uuid' => ['attempt'], 'route_name' => 'workflows.signing.attempts.cancel'],
            ['method' => 'POST', 'path' => 'signing/attempts/{attempt}/reconcile', 'handler' => ReconcileSigningAttemptAction::class, 'input' => ReconcileSigningAttemptInput::class, 'operation_id' => 'workflows.signing.attempts.reconcile', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 202, 'where_uuid' => ['attempt'], 'route_name' => 'workflows.signing.attempts.reconcile'],
            ['method' => 'POST', 'path' => 'signing/profiles', 'handler' => SaveSigningProfileAction::class, 'input' => SaveSigningProfileInput::class, 'operation_id' => 'workflows.signing.profiles.create', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 201, 'route_name' => 'workflows.signing.profiles.create'],
            ['method' => 'POST', 'path' => 'signing/personnel-cases/preview', 'handler' => PreparePersonnelCaseAction::class, 'handler_method' => 'preview', 'input' => PersonnelCasePreviewInput::class, 'operation_id' => 'workflows.signing.personnel.preview', 'success_status' => 200, 'route_name' => 'workflows.signing.personnel.preview'],
            ['method' => 'POST', 'path' => 'signing/personnel-cases', 'handler' => PreparePersonnelCaseAction::class, 'input' => PreparePersonnelCaseInput::class, 'operation_id' => 'workflows.signing.personnel.create', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 202, 'route_name' => 'workflows.signing.personnel.create'],
            ['method' => 'PUT', 'path' => 'signing/personnel-drafts/{draft}', 'handler' => SavePersonnelDraftAction::class, 'input' => SavePersonnelDraftInput::class, 'operation_id' => 'workflows.signing.personnel.save_draft', 'mutation' => true, 'require_idempotency_key' => true, 'where_uuid' => ['draft'], 'route_name' => 'workflows.signing.personnel.save_draft'],
            ['method' => 'POST', 'path' => 'signing/personnel-drafts/{draft}/decision', 'handler' => DecidePersonnelDraftAction::class, 'input' => DecidePersonnelDraftInput::class, 'operation_id' => 'workflows.signing.personnel.decide_draft', 'mutation' => true, 'require_idempotency_key' => true, 'where_uuid' => ['draft'], 'route_name' => 'workflows.signing.personnel.decide_draft'],
            ['method' => 'POST', 'path' => 'signing/personnel-batches/{batch}/stop', 'handler' => StopPersonnelBatchAction::class, 'input' => StopPersonnelBatchInput::class, 'operation_id' => 'workflows.signing.personnel.stop_batch', 'mutation' => true, 'require_idempotency_key' => true, 'where_uuid' => ['batch'], 'route_name' => 'workflows.signing.personnel.stop_batch'],
        ];

        $contextFactory = static function (Request $request, array $spec): OperationContext {
            $isWrite = strtoupper((string) $spec['method']) !== 'GET';
            $keyHeader = $request->headers->all('Idempotency-Key');
            $key = $keyHeader[0] ?? null;
            if ($isWrite && (count($keyHeader) !== 1 || !is_string($key) || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $key) !== 1)) {
                throw WorkflowsProblems::fromCode('idempotency_key_required', 400);
            }

            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new OperationContext(
                appId: 'crm',
                accountId: $zero,
                activeScopeId: $zero,
                scopeMode: 'company',
                visibleScopeIds: [],
                actorId: $zero,
                activeRoleId: null,
                scopePath: null,
                licensedAppSlots: [],
                policyEpoch: 1,
                operationId: $zero,
                idempotencyKey: is_string($key) ? $key : null,
                traceparent: (string) $request->header('traceparent', '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'),
                deadline: (int) hrtime(true) + 5_000_000_000,
                channel: 'rest',
            );
        };

        $router->prefix('api/v1/processes')
            ->middleware(['api', WorkflowHttpBoundary::class])
            ->group(static function (Router $group) use ($app, $readSpecs, $signingReadSpecs, $signingExportSpecs, $writeSpecs, $contextFactory, $noStoreResponder, $csvNoStoreResponder): void {
                $group->middleware('throttle:api-read')->group(static function (Router $readGroup) use ($app, $readSpecs, $signingReadSpecs, $signingExportSpecs, $contextFactory, $noStoreResponder, $csvNoStoreResponder): void {
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $readSpecs, $contextFactory);
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $signingReadSpecs, $contextFactory, responder: $noStoreResponder);
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $signingExportSpecs, $contextFactory, responder: $csvNoStoreResponder);
                });
                $group->middleware('throttle:api-write')->group(static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($writeGroup, $app, $writeSpecs, $contextFactory);
                });
            });

        $router->post(SigningWireAdmission::PATH, CheckSigningSafeAccessWireHandler::class)
            ->name(SigningWireAdmission::OPERATION);
        $router->post(SigningWireAdmission::SIMULATOR_RECEIPT_PATH, ReceiveSimulatedSigningReceiptWireHandler::class)
            ->name(SigningWireAdmission::SIMULATOR_RECEIPT_OPERATION);
    }
}
