<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Presentation\Wire\MessengerErasureWireController;
use FlexCrm\Modules\Notifications\Presentation\Wire\NotificationDispatchWireController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

/**
 * Resolves deployed tenant binding, signed Wire route metadata, and verified non-Wire principals for apps/messenger.
 */
final class MessengerHttpTenantResolver
{
    /** @var list<string> */
    private const array CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    public const string APPEND_BLOCKS_PATH = '/internal/v1/messenger/messages/append-structured-blocks';
    public const string APPEND_BLOCKS_OPERATION = 'messenger.messages.append_structured_blocks';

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
        $method = $request->method();

        if ($method === 'POST' && $path === MessengerErasureWireController::PURGE_PATH) {
            return [
                'protocol' => self::wireProtocol($app, true),
                'operation' => new WireOperation(MessengerErasureWireController::PURGE_OPERATION, 'POST', $path),
            ];
        }

        if ($method === 'GET' && preg_match('/\A\/internal\/v1\/messenger\/erasure\/[0-9a-f-]{36}\z/i', $path) === 1) {
            return [
                'protocol' => self::wireProtocol($app, false),
                'operation' => new WireOperation(MessengerErasureWireController::STATUS_OPERATION, 'GET', $path, mutation: false),
            ];
        }

        if ($method === 'POST' && $path === NotificationDispatchWireController::PATH) {
            return [
                'protocol' => self::wireProtocol($app, true),
                'operation' => new WireOperation(NotificationDispatchWireController::OPERATION, 'POST', $path),
            ];
        }

        if ($method === 'POST' && $path === self::APPEND_BLOCKS_PATH) {
            return [
                'protocol' => self::wireProtocol($app, true),
                'operation' => new WireOperation(self::APPEND_BLOCKS_OPERATION, 'POST', $path),
            ];
        }

        return null;
    }

    public static function principalSelection(Application $app, Request $request, CellTenantBinding $deployed): ?Selection
    {
        $access = $request->attributes->get(MessengerAccess::class);
        if (!$access instanceof MessengerAccess) {
            return null;
        }

        $scope = $access->scope;
        $binding = $scope->binding;
        $generation = $binding?->recoveryGeneration;
        // $deployed is checked later by SafeTenantRuntime. Do not copy it when this proof omitted recovery generation.
        if ($binding === null || $generation === null) {
            return null;
        }

        return Selection::tenant(
            new IsolationIdentity('account', $scope->accountId),
            new ProfileRef(CellTenantBinding::DEFAULT_PROFILE, 1),
            [],
            new BindingExpectation($binding->resourceRef, $scope->incarnation, $generation),
        );
    }

    private static function wireProtocol(Application $app, bool $requireReadReplayProtection): WireProtocol
    {
        $dir = $app->make('config')->get('messenger.wire_key_directory');
        if (!is_string($dir) || $dir === '') {
            $dir = (string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire');
        }

        return new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', self::CELLS, 'central', 'Context-Sig', 'company_id', 'company_mode'),
            new MountedWireKeys(new FileSecrets($dir)),
            requireReadReplayProtection: $requireReadReplayProtection,
        );
    }
}
