<?php

declare(strict_types=1);

namespace FlexCrm\Files;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Tenancy\CellTenantRuntimeFactory;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Throwable;

/**
 * Verified tenant runtime and pre-boundary admission for apps/files.
 *
 * A missing tenant or Wire proof does not enter a central frame.
 */
final class FilesHttpTenantResolver
{
    /** @var list<string> */
    private const array CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    /**
     * Published Wire paths. False means a read (no idempotency key required at admission).
     *
     * @var array<string, bool>
     */
    private const array WIRE_MUTATIONS = [
        '/internal/v1/collab/comments/add' => true,
        '/internal/v1/collab/comments/list' => false,
        '/internal/v1/collab/documents/describe' => false,
        '/internal/v1/collab/documents/propose-edit' => true,
        '/internal/v1/collab/documents/read-excerpt' => false,
        '/internal/v1/collab/documents/search-content' => false,
        '/internal/v1/collab/proposals/commit' => true,
        '/internal/v1/collab/proposals/get-status' => false,
        '/internal/v1/files/acl/bump-permission-version' => true,
        '/internal/v1/files/acl/evaluate-batch' => false,
        '/internal/v1/files/blobs/bind-pointer' => true,
        '/internal/v1/files/documents/apply-proposal' => true,
        '/internal/v1/files/documents/get-read-snapshot' => false,
        '/internal/v1/files/drives/ensure-entity-drive' => true,
        '/internal/v1/files/entities/exists-batch' => false,
        '/internal/v1/files/entities/get-summary-batch' => false,
        '/internal/v1/files/entities/resolve-access-batch' => false,
        '/internal/v1/files/folders/create' => true,
        '/internal/v1/files/folders/list' => false,
        '/internal/v1/files/legal-holds/evaluate-batch' => false,
        '/internal/v1/files/legal-holds/place' => true,
        '/internal/v1/files/legal-holds/release' => true,
        '/internal/v1/files/nodes/copy-to-entity-drive' => true,
        '/internal/v1/files/nodes/create-collab-document' => true,
        '/internal/v1/files/nodes/create-univer-sheet' => true,
        '/internal/v1/files/nodes/detach-pointers' => true,
        '/internal/v1/files/nodes/get-erasure-status' => false,
        '/internal/v1/files/nodes/get-meta' => false,
        '/internal/v1/files/nodes/get-meta-batch' => false,
        '/internal/v1/files/nodes/move' => true,
        '/internal/v1/files/nodes/promote-from-personal-drive' => true,
        '/internal/v1/files/nodes/request-erasure' => true,
        '/internal/v1/files/nodes/search' => false,
        '/internal/v1/files/nodes/update-grant' => true,
        '/internal/v1/files/revisions/commit-rendered' => true,
        '/internal/v1/files/templates/render-from-snapshot' => true,
        '/internal/v1/files/templates/render-to-folder' => true,
        '/internal/v1/files/uploads/create-session' => true,
        '/internal/v1/sheets/ranges/export-csv' => true,
        '/internal/v1/sheets/ranges/read' => false,
        '/internal/v1/sheets/workbooks/apply-proposal' => true,
        '/internal/v1/sheets/workbooks/describe' => false,
        '/internal/v1/templates/templates/describe-variables' => false,
        '/internal/v1/templates/templates/list' => false,
        '/internal/v1/templates/templates/render-from-entity' => true,
    ];

    public static function register(Application $app): void
    {
        $app->singleton(TenantRuntime::class, static fn (Application $app): TenantRuntime => CellTenantRuntimeFactory::buildRuntime(
            static fn (): ?CellTenantBinding => self::deployedBinding($app),
        ));

        $app->singleton(CellHttpTenantAdmission::class, static fn (Application $app): CellHttpTenantAdmission => new CellHttpTenantAdmission(
            static fn (): ?CellTenantBinding => self::deployedBinding($app),
            static fn (Request $request): ?array => self::wireRoute($app, $request),
            static fn (Request $request, CellTenantBinding $deployed): ?Selection => self::principalSelection($request, $deployed),
        ));

        $app->singleton(ContextRequestBoundary::class, static fn (Application $app): ContextRequestBoundary => CellTenantRuntimeFactory::buildBoundary(
            $app->make(TenantRuntime::class),
            $app,
            static fn (Request $request): Selection => CellHttpTenantAdmission::resolveSelection($request, $app, 'files.tenancy.http_admission'),
        ));
    }

    public static function deployedBinding(Application $app): ?CellTenantBinding
    {
        if ($app->bound(CellProcessScope::class)) {
            try {
                $scope = $app->make(CellProcessScope::class)->resolve();
                $recovery = $scope->binding?->recoveryGeneration;
                if ($scope->binding !== null && is_string($recovery) && $recovery !== '') {
                    return new CellTenantBinding(
                        $scope->accountId,
                        $scope->incarnation,
                        $scope->binding->resourceRef,
                        $recovery,
                    );
                }
            } catch (Throwable) {
                // Fall through to explicit runtime config or process env.
            }
        }

        $configured = CellTenantBinding::fromArray($app->make('config')->get('runtime.tenant_binding'));
        if ($configured !== null) {
            return $configured;
        }

        foreach (['FILES_', 'CELL_'] as $prefix) {
            $binding = CellTenantBinding::fromArray([
                'account_id' => self::env($prefix.'ACCOUNT_ID'),
                'incarnation' => self::env($prefix.'TENANT_INCARNATION'),
                'resource_ref' => self::env($prefix.'TENANT_RESOURCE_REF'),
                'recovery_generation' => self::env($prefix.'TENANT_RECOVERY_GENERATION'),
            ]);
            if ($binding !== null) {
                return $binding;
            }
        }

        return null;
    }

    /**
     * @return array{protocol: WireProtocol, operation: WireOperation}|null
     */
    public static function wireRoute(Application $app, Request $request): ?array
    {
        $path = $request->getPathInfo();
        $method = $request->method();
        if ($method === 'GET' && preg_match('#\A/internal/v1/files/nodes/erasure/[0-9A-Fa-f-]{36}\z#', $path) === 1) {
            return self::wire($app, $request, $method, $path, false);
        }
        if ($method !== 'POST' || !isset(self::WIRE_MUTATIONS[$path])) {
            return null;
        }

        return self::wire($app, $request, $method, $path, self::WIRE_MUTATIONS[$path]);
    }

    public static function principalSelection(Request $request, CellTenantBinding $deployed): ?Selection
    {
        $scope = $request->attributes->get(ScopeContext::class);
        if (!$scope instanceof ScopeContext || $scope->scopeMode->isSystem()) {
            return null;
        }

        $recovery = $scope->binding?->recoveryGeneration ?? $deployed->recoveryGeneration;
        if ($recovery === null || $recovery === '') {
            return null;
        }

        return Selection::tenant(
            new IsolationIdentity('account', $scope->accountId),
            new ProfileRef(CellTenantBinding::DEFAULT_PROFILE, 1),
            [],
            new BindingExpectation(
                $scope->binding?->resourceRef ?? $deployed->resourceRef,
                $scope->incarnation,
                $recovery,
            ),
        );
    }

    /**
     * @return array{protocol: WireProtocol, operation: WireOperation}
     */
    private static function wire(Application $app, Request $request, string $method, string $path, bool $mutation): array
    {
        $suffix = $request->headers->get('FlexCrm-Context-Sig');
        $slug = strtolower(trim(str_replace(['/', '-'], '_', $path), '_'));

        return [
            'protocol' => new WireProtocol(
                new WireHeaderConfig(
                    'FlexCrm',
                    'files',
                    self::CELLS,
                    'central',
                    is_string($suffix) && $suffix !== '' ? 'Context-Sig' : 'Signature',
                ),
                new MountedWireKeys(new FileSecrets(self::wireKeyDirectory($app))),
                requireReadReplayProtection: false,
            ),
            'operation' => new WireOperation('files.'.$slug, $method, $path, $mutation),
        ];
    }

    private static function wireKeyDirectory(Application $app): string
    {
        $configured = $app->make('config')->get('files.wire_key_directory');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return self::env('FILES_WIRE_KEY_DIR') ?? '/run/secrets/files/wire';
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
