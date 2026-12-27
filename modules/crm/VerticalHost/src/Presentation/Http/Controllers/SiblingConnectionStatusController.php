<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation\Http\Controllers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusContextResolver;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\InstallationDiagnosticsAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Requests\VerticalRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Live HTTP controller for `GET /federated/v1/connection/status` and
 * `GET /api/v1/admin/installations/aifina/diagnostics` (`C74-BLK-02` / `DEV-C74-04`).
 *
 * Enforces:
 * - `AccessProof` authentication (`401` if absent).
 * - `S04`: DB projection is read in a short scoped transaction and CLOSED before calling
 *   `ProxymaSiblingGateway::fetchConnectionStatus()`, followed by a fresh post-flight DB read (`Z311`).
 * - Strictly read-only (`allows_rebind=false`, `effects_created=0`, `Cache-Control: no-store`).
 * - Zero fallback stubs: fails closed when projection, app snapshot, or runtime context is absent.
 */
final readonly class SiblingConnectionStatusController
{
    private const int DEFAULT_BUDGET_NS = 5_000_000_000;

    public function __construct(
        private ScopedDatabasePort $database,
        private VerticalRequest $admission,
        private SiblingConnectionStatusProjection $projection,
        private SiblingConnectionStatusContextResolver $contextResolver,
        private ProxymaSiblingGateway $gateway,
        private AiFinaFederatedModule $federatedModule = new AiFinaFederatedModule(),
        private InstallationDiagnosticsAdapter $diagnosticsAdapter = new InstallationDiagnosticsAdapter(),
    ) {}

    public function show(Request $request): JsonResponse
    {
        $proof = $this->admission->proof($request);
        $accountId = $proof->accountId();
        $companyId = $proof->companyId();

        $requestedAction = $this->queryStringOrDefault($request, 'action', AiFinaFederatedModule::CONNECTION_STATUS_ALLOWED_ACTION);
        $targetOrgId = $this->nullableQueryString($request, 'targetOrgId')
            ?? $this->nullableQueryString($request, 'target_org_id')
            ?? $this->nullableQueryString($request, 'expected_org_id');

        $resolved = $this->contextResolver->resolve($proof);
        if ($resolved === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.connection_status_access_denied',
                detail: 'Unable to resolve active authorization context for connection status.',
                context: [
                    'placement_code' => AiFinaFederatedModule::CONNECTION_STATUS_PLACEMENT_CODE,
                    'return_parent' => AiFinaFederatedModule::CONNECTION_STATUS_RETURN_PARENT,
                    'existing_pair_preserved' => true,
                    'allows_rebind' => false,
                    'effects_created' => 0,
                ],
                httpStatusOverride: 403,
            );
        }

        // Phase 1: Short DB read transaction for live sibling.connection.status projection (closed before network I/O, S04).
        $snapshot = $this->database->run(fn (): array => $this->projection->load($accountId, $companyId));
        if ($snapshot['app'] === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.connection_pair_missing',
                detail: 'iFina application is not installed for the active account.',
                context: [
                    'placement_code' => AiFinaFederatedModule::CONNECTION_STATUS_PLACEMENT_CODE,
                    'return_parent' => AiFinaFederatedModule::CONNECTION_STATUS_RETURN_PARENT,
                    'existing_pair_preserved' => false,
                    'allows_rebind' => false,
                    'effects_created' => 0,
                ],
                httpStatusOverride: 409,
            );
        }

        $nowNs = hrtime(true);
        $deadlineNs = $nowNs + self::DEFAULT_BUDGET_NS;

        $payload = $this->federatedModule->authorizeAndExecuteConnectionStatusRead(
            app: $snapshot['app'],
            ctx: $resolved['context'],
            pairBindings: $snapshot['pair_bindings'],
            apiStatusFetcher: fn (array $authorized): array => $this->gateway->fetchConnectionStatus(
                accountId: $accountId,
                companyId: $companyId,
                authorized: $authorized,
                deadlineMonotonicNs: $deadlineNs,
                nowMonotonicNs: hrtime(true),
            ),
            syncIntents: $snapshot['sync_intents'],
            localReconciliationPosition: $snapshot['local_reconciliation_position'],
            seatSnapshot: $resolved['seat_snapshot'],
            requestedAction: $requestedAction,
            targetOrgId: $targetOrgId,
            // Phase 3: Fresh post-flight DB + authorization read before returning delayed response (Z311).
            postFlightStateProvider: function () use ($proof, $accountId, $companyId): array {
                $postResolved = $this->contextResolver->resolve($proof);
                if ($postResolved === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'aifina.connection_status_access_denied',
                        detail: 'Authorization context was revoked during connection status check.',
                        context: [
                            'placement_code' => AiFinaFederatedModule::CONNECTION_STATUS_PLACEMENT_CODE,
                            'return_parent' => AiFinaFederatedModule::CONNECTION_STATUS_RETURN_PARENT,
                            'existing_pair_preserved' => true,
                            'allows_rebind' => false,
                            'effects_created' => 0,
                        ],
                        httpStatusOverride: 403,
                    );
                }

                $postSnapshot = $this->database->run(fn (): array => $this->projection->load($accountId, $companyId));
                if ($postSnapshot['app'] === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'aifina.connection_pair_missing',
                        detail: 'iFina installation disappeared during connection status check.',
                        context: [
                            'placement_code' => AiFinaFederatedModule::CONNECTION_STATUS_PLACEMENT_CODE,
                            'return_parent' => AiFinaFederatedModule::CONNECTION_STATUS_RETURN_PARENT,
                            'existing_pair_preserved' => false,
                            'allows_rebind' => false,
                            'effects_created' => 0,
                        ],
                        httpStatusOverride: 409,
                    );
                }

                return [
                    'app' => $postSnapshot['app'],
                    'context' => $postResolved['context'],
                    'pair_bindings' => $postSnapshot['pair_bindings'],
                    'seat_snapshot' => $postResolved['seat_snapshot'],
                    'permissions_version' => $postResolved['permissions_version'],
                    'f1_read_only_profile' => $postResolved['f1_read_only_profile'],
                    'adapter_version' => $postResolved['adapter_version'],
                    'ui_schema_version' => $postResolved['ui_schema_version'],
                    'transport_version' => $postResolved['transport_version'],
                    'enabled_placement_codes' => $postResolved['enabled_placement_codes'],
                    'enabled_company_ids' => $postResolved['enabled_company_ids'],
                    'disabled_placements_by_company' => $postResolved['disabled_placements_by_company'],
                ];
            },
            permissionsVersion: $resolved['permissions_version'],
            f1ReadOnlyProfile: $resolved['f1_read_only_profile'],
            adapterVersion: $resolved['adapter_version'],
            uiSchemaVersion: $resolved['ui_schema_version'],
            transportVersion: $resolved['transport_version'],
            enabledPlacementCodes: $resolved['enabled_placement_codes'],
            enabledCompanyIds: $resolved['enabled_company_ids'],
            disabledPlacementsByCompany: $resolved['disabled_placements_by_company'],
        );

        return (new JsonResponse($payload, 200))
            ->header('Cache-Control', 'no-store');
    }

    public function diagnostics(Request $request): JsonResponse
    {
        $proof = $this->admission->proof($request);
        $accountId = $proof->accountId();
        $companyId = $proof->companyId();

        $resolved = $this->contextResolver->resolve($proof);
        if ($resolved === null) {
            return (new JsonResponse([
                'contractVersion' => InstallationDiagnosticsAdapter::CONTRACT_VERSION,
                'kind' => 'problem',
                'status' => 403,
                'code' => 'installation.diagnostics.access_denied',
                'detail' => 'Unable to resolve active authorization context for installation diagnostics.',
                'permissionsVersion' => sprintf('p%d', max(1, $proof->policyEpoch())),
                'policyEpoch' => max(1, $proof->policyEpoch()),
                'returnParent' => InstallationDiagnosticsAdapter::EMPLOYEE_RETURN_PARENT,
                'ownerContact' => InstallationDiagnosticsAdapter::DEFAULT_OWNER_CONTACT,
                'recoveryAction' => 'contact_owner',
                'workspaceRequiresAppSeat' => true,
                'containsFinancialData' => false,
                'effectsCount' => 0,
            ], 403))->header('Cache-Control', 'no-store');
        }

        $snapshot = $this->database->run(fn (): array => $this->projection->load($accountId, $companyId));
        $app = $snapshot['app'];

        $manifestVersion = InstallationDiagnosticsAdapter::SUPPORTED_MANIFEST_SCHEMA_VERSION;
        if ($app !== null && isset($app->manifestSnapshot['manifest_schema_version']) && is_string($app->manifestSnapshot['manifest_schema_version'])) {
            $manifestVersion = $app->manifestSnapshot['manifest_schema_version'];
        }

        $installationMetadata = [
            'installationId' => $app !== null ? $app->id : 'inst_missing',
            'environment' => $resolved['environment'],
            'lifecycleState' => $app !== null ? $app->lifecycleState->value : 'uninstalled',
            'manifestSchemaVersion' => $manifestVersion,
            'adapterVersion' => $resolved['adapter_version'],
        ];

        $result = $this->diagnosticsAdapter->diagnoseOrProblem(
            activeCompanyId: $companyId,
            actorRoles: $resolved['actor_roles'],
            actorCapabilities: $resolved['context']->activeCapabilities,
            policyEpoch: $resolved['context']->roleEpoch,
            permissionsVersion: $resolved['permissions_version'],
            installationMetadata: $installationMetadata,
            pairBindings: $snapshot['pair_bindings'],
            seatPoolMetadata: $resolved['seat_pool_metadata'],
            ownerDecision: $resolved['owner_decision'],
            requestedOperation: $this->queryStringOrDefault($request, 'operation', InstallationDiagnosticsAdapter::ALLOWED_OPERATION),
            requestedCompanyId: $this->nullableQueryString($request, 'companyId') ?? $this->nullableQueryString($request, 'company_id'),
            diagnosticsOperationPresent: $app !== null,
            ownerContact: $resolved['owner_contact'],
            isAccountOwner: $resolved['context']->isAccountOwner,
        );

        $status = ($result['kind'] ?? '') === 'problem' ? (int) ($result['status'] ?? 403) : 200;

        return (new JsonResponse($result, $status))
            ->header('Cache-Control', 'no-store');
    }

    private function queryStringOrDefault(Request $request, string $key, string $default): string
    {
        $val = $request->query($key);

        return is_string($val) && trim($val) !== '' ? trim($val) : $default;
    }

    private function nullableQueryString(Request $request, string $key): ?string
    {
        $val = $request->query($key);

        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }
}
