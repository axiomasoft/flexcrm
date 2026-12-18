<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Audit\Domain\AuditAccess;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\EraseSubjectWireEndpoint;
use FlexCrm\Modules\Audit\Presentation\Http\AuditPrincipal;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\FeedModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

/**
 * Resolves deployed tenant binding, signed Wire route metadata, and verified non-Wire principals for apps/feed.
 */
final class FeedHttpTenantResolver
{
    /** @var list<string> */
    private const array CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    public static function deployedBinding(Application $app): ?CellTenantBinding
    {
        if ($app->bound(CellProcessScope::class)) {
            try {
                $scope = $app->make(CellProcessScope::class)->resolve();
                if ($scope->binding !== null) {
                    return new CellTenantBinding(
                        $scope->accountId,
                        $scope->incarnation,
                        $scope->binding->resourceRef,
                        $scope->binding->recoveryGeneration,
                    );
                }
            } catch (Throwable) {
                // Fall through to explicit runtime config binding if process env is absent.
            }
        }

        return CellTenantBinding::fromArray($app->make('config')->get('runtime.tenant_binding'));
    }

    /**
     * @return array{protocol: WireProtocol, operation: WireOperation}|null
     */
    public static function wireRoute(Application $app, Request $request): ?array
    {
        $path = $request->getPathInfo();
        $operation = FeedModuleManifest::PROJECT_WIRE_ROUTES[$path] ?? null;
        if ($request->method() === 'POST' && ($operation !== null || $path === EraseSubjectWireEndpoint::PATH)) {
            $dir = $app->make('config')->get('feed.wire_key_directory');
            if (!is_string($dir) || $dir === '') {
                $dir = (string) (getenv('FEED_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/feed/wire');
            }

            $protocol = new WireProtocol(
                new WireHeaderConfig('FlexCrm', 'feed', self::CELLS, 'central', 'Context-Sig', 'company_id', 'company_mode'),
                new MountedWireKeys(new FileSecrets($dir)),
            );
            if ($operation !== null) {
                $request->attributes->set(WireProtocol::class, $protocol);
            }

            return [
                'protocol' => $protocol,
                'operation' => new WireOperation($operation ?? EraseSubjectWireEndpoint::OPERATION, 'POST', $path),
            ];
        }

        return null;
    }

    public static function principalSelection(Application $app, Request $request, CellTenantBinding $deployed): ?Selection
    {
        $access = $request->attributes->get(FeedAccess::class);
        if (!$access instanceof FeedAccess) {
            $access = $request->attributes->get(AuditAccess::class);
        }
        if (!$access instanceof FeedAccess && !$access instanceof AuditAccess && $app->bound(AuditPrincipal::class)) {
            $token = $request->bearerToken();
            if (is_string($token) && $token !== '') {
                try {
                    $access = $app->make(AuditPrincipal::class)->resolve($request);
                } catch (Throwable) {
                    return null;
                }
            }
        }
        if (!$access instanceof FeedAccess && !$access instanceof AuditAccess) {
            return null;
        }

        $scope = $access->scope;

        return Selection::tenant(
            new IsolationIdentity('account', $scope->accountId),
            new ProfileRef(CellTenantBinding::DEFAULT_PROFILE, 1),
            [],
            new BindingExpectation(
                $scope->binding?->resourceRef ?? $deployed->resourceRef,
                $scope->incarnation,
                $scope->binding?->recoveryGeneration ?? $deployed->recoveryGeneration,
            ),
        );
    }
}
