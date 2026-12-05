<?php

declare(strict_types=1);

namespace FlexCrm\Ai\Tenancy;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\AgentRuntime\Presentation\SmetaWireController;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma\WebhookProxymaWireEndpoint;
use FlexCrm\Modules\ExternalEgress\Presentation\Wire\ProxymaWireController;
use FlexCrm\Modules\KnowledgeRag\Presentation\RagWireController;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

/**
 * Resolves deployed tenant binding, signed Wire route metadata, and verified non-Wire principals for apps/ai.
 */
final class AiHttpTenantResolver
{
    /** @var list<string> */
    private const array CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    public static function deployedBinding(Application $app): ?CellTenantBinding
    {
        $config = $app->make('config');
        $defaults = $config->get('proxyma.policy.project_defaults', []);
        if (is_array($defaults)) {
            $binding = CellTenantBinding::fromArray([
                'account_id' => $defaults['tenant_account_id'] ?? null,
                'incarnation' => $defaults['tenant_incarnation'] ?? null,
                'resource_ref' => $defaults['tenant_resource_ref'] ?? null,
                'recovery_generation' => $defaults['tenant_recovery_generation'] ?? null,
            ]);
            if ($binding !== null) {
                return $binding;
            }
        }

        $configured = CellTenantBinding::fromArray($config->get('runtime.tenant_binding'));
        if ($configured !== null) {
            return $configured;
        }

        return CellTenantBinding::fromArray([
            'account_id' => getenv('CELL_ACCOUNT_ID') ?: null,
            'incarnation' => getenv('CELL_TENANT_INCARNATION') ?: null,
            'resource_ref' => getenv('CELL_TENANT_RESOURCE_REF') ?: null,
            'recovery_generation' => getenv('CELL_TENANT_RECOVERY_GENERATION') ?: null,
        ]);
    }

    /**
     * @return array{protocol: WireProtocol, operation: WireOperation}|null
     */
    public static function wireRoute(Application $app, Request $request): ?array
    {
        $path = $request->getPathInfo();
        $method = $request->method();
        if ($method !== 'POST') {
            return null;
        }

        if ($path === WebhookProxymaWireEndpoint::PATH) {
            return [
                'protocol' => self::wireProtocol($app, 'Context-Sig', 'company_id', 'company_mode', true),
                'operation' => new WireOperation(WebhookProxymaWireEndpoint::OPERATION, 'POST', $path),
            ];
        }

        if (str_starts_with($path, ProxymaWireController::PATH)) {
            $suffix = substr($path, strlen(ProxymaWireController::PATH));
            $operation = ProxymaWireController::OPERATIONS[$suffix] ?? null;
            if ($operation !== null) {
                return [
                    'protocol' => self::wireProtocol($app, 'Context-Sig', 'scope_id', 'scope_mode', false),
                    'operation' => new WireOperation(
                        'ai.proxyma.'.$operation,
                        'POST',
                        $path,
                        mutation: $operation === 'execute_submission' || $operation === 'reconcile_submission',
                    ),
                ];
            }
        }

        $smetaOps = [
            SmetaWireController::ANALYZE => 'ai.construction_ai.analyze_smeta_421pr',
            SmetaWireController::PROPOSE => 'ai.construction_ai.propose_smeta_repair',
        ];
        if (isset($smetaOps[$path])) {
            return [
                'protocol' => $app->make(WireProtocol::class),
                'operation' => new WireOperation($smetaOps[$path], 'POST', $path),
            ];
        }

        if (isset(RagWireController::ROUTES[$path])) {
            $opName = RagWireController::ROUTES[$path];

            return [
                'protocol' => $app->make(WireProtocol::class),
                'operation' => new WireOperation(
                    $opName,
                    'POST',
                    $path,
                    mutation: $opName === 'ai.knowkit.purge_subject',
                ),
            ];
        }

        return null;
    }

    public static function principalSelection(Application $app, Request $request, CellTenantBinding $deployed): ?Selection
    {
        if ($request->method() !== 'POST' || !in_array($request->getPathInfo(), ['/mcp', '/api/mcp'], true)
            || !$app->bound(FlexMcpScopeAuthenticator::class)) {
            return null;
        }

        try {
            $scope = $app->make(FlexMcpScopeAuthenticator::class)->authenticate(
                $request->getRequestUri(),
                $request->headers->all(),
            );
        } catch (Throwable) {
            return null;
        }

        $resourceRef = self::proofString($scope, 'resourceRef');
        $incarnation = self::proofString($scope, 'incarnation');
        $generation = self::proofString($scope, 'recoveryGeneration');
        // $deployed is checked later by SafeTenantRuntime. Do not copy it when this proof omitted recovery generation.
        if ($resourceRef === null || $incarnation === null || $generation === null) {
            return null;
        }

        return Selection::tenant(
            new IsolationIdentity('account', $scope->accountId),
            new ProfileRef(CellTenantBinding::DEFAULT_PROFILE, 1),
            [],
            new BindingExpectation($resourceRef, $incarnation, $generation),
        );
    }

    private static function proofString(object $scope, string $field): ?string
    {
        if (!property_exists($scope, $field)) {
            return null;
        }
        $value = $scope->{$field};

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function wireProtocol(
        Application $app,
        string $signatureSuffix,
        string $scopeIdClaim,
        string $scopeModeClaim,
        bool $requireReadReplayProtection,
    ): WireProtocol {
        $dir = (string) $app->make('config')->get('proxyma.policy.project_defaults.wire_key_directory', '/run/secrets/ai/wire');

        return new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'ai', self::CELLS, 'central', $signatureSuffix, $scopeIdClaim, $scopeModeClaim),
            new MountedWireKeys(new FileSecrets($dir)),
            requireReadReplayProtection: $requireReadReplayProtection,
        );
    }
}
