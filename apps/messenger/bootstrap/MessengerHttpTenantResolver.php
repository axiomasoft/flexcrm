<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Kernel\Scope\{ScopeContext, ScopeMode, SchemaSearchPath, TenantBindingExpectation};
use FlexCrm\Modules\Messenger\Infrastructure\Wire\EntityDiscussionNonceStore;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCrm\Modules\Messenger\Presentation\Wire\MessengerErasureWireController;
use FlexCrm\Modules\Notifications\Presentation\Wire\NotificationDispatchWireController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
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

        $configured = CellTenantBinding::fromArray($app->make('config')->get('runtime.tenant_binding'));
        if ($configured !== null) {
            return $configured;
        }

        $readEnv = static function (string $name): ?string {
            $value = getenv($name);

            return ($value === false || $value === '') ? null : $value;
        };

        foreach (['MESSENGER_', 'CELL_'] as $prefix) {
            $raw = [
                'account_id' => $readEnv($prefix.'ACCOUNT_ID'),
                'incarnation' => $readEnv($prefix.'TENANT_INCARNATION'),
                'resource_ref' => $readEnv($prefix.'TENANT_RESOURCE_REF'),
                'recovery_generation' => $readEnv($prefix.'TENANT_RECOVERY_GENERATION'),
            ];
            if (array_filter($raw, static fn (?string $v): bool => $v !== null) === []) {
                continue;
            }
            $binding = CellTenantBinding::fromArray($raw);
            if ($binding === null || $binding->resourceRef !== 'account:'.$binding->accountId) {
                return null;
            }

            return $binding;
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

        if ($path === MessengerModuleManifest::READ_MESSAGE_REFERENCE_PATH) {
            // Admit this signed read using the shared nonce store. Principal selection then uses
            // the verified binding and never asks the generic Wire resolver to claim it again.
            $protocol = self::wireProtocol($app, true, true);
            $operation = new WireOperation(MessengerModuleManifest::READ_MESSAGE_REFERENCE_OPERATION, 'POST', $path, mutation: false);
            $raw = new WireRequest($request->getRealMethod(), $request->getRequestUri(), $request->headers->all(), $request->getContent());
            try {
                if (!$request->isSecure() || $method !== 'POST' || $raw->path !== $path || $request->headers->has('X-HTTP-Method-Override')
                    || strlen($raw->body) > 4096) {
                    throw new WireError('invalid_reference_route', 403, 'Secure message reference route required.');
                }
                $call = $protocol->verifyRequest($raw, $operation);
                $identity = $call->context;
                $deployed = self::deployedBinding($app);
                if ($identity->issuerCell !== 'crm' || $identity->audienceCell !== 'messenger' || $identity->scopeMode !== ScopeMode::Scoped
                    || !$identity->scopeId || !$identity->activeRoleId || !$identity->activeRoleSlug
                    || min($identity->roleRevision, $identity->policyEpoch, $identity->orgEpoch, $identity->accessEpoch) < 1
                    || $deployed === null || $identity->accountId !== $deployed->accountId || $identity->incarnation !== $deployed->incarnation) {
                    throw new WireError('reference_authority_denied', 403, 'Scoped CRM read authority required.');
                }
                $scope = new ScopeContext('flexcrm', $identity->accountId, $identity->incarnation, $identity->scopeId,
                    ScopeMode::Scoped, [$identity->scopeId], $identity->actorId, $identity->activeRoleId,
                    SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
                    activeRoleSlug: $identity->activeRoleSlug, scopeGucNoun: 'company',
                    binding: new TenantBindingExpectation($deployed->resourceRef, $deployed->incarnation, $deployed->recoveryGeneration),
                    statementTimeoutMs: $call->deadline->statementTimeoutMs());
                $request->attributes->set(MessengerAccess::class, new MessengerAccess($scope, false,
                    ['comms.messenger.enabled', 'messenger.channel.read'], array_replace($identity->claims(), [
                        'issuer_cell' => 'messenger', 'audience_cell' => 'crm',
                    ])));
                $request->attributes->set(WireCall::class, $call);
                $request->attributes->set(WireProtocol::class, $protocol);
            } catch (WireError $error) {
                $rejected = $protocol->rejectRequest($raw, $error);
                throw new HttpResponseException(new Response($rejected->body, $rejected->status, $rejected->headers));
            }

            return null;
        }

        if (isset(MessengerModuleManifest::PROJECT_WIRE_ROUTES[$path])) {
            $protocol = self::wireProtocol($app, true);
            $operation = new WireOperation(MessengerModuleManifest::PROJECT_WIRE_ROUTES[$path], 'POST', $path);
            $raw = new WireRequest($request->getRealMethod(), $request->getRequestUri(), $request->headers->all(), $request->getContent());
            try {
                if (!$request->isSecure() || $method !== 'POST' || $request->headers->has('X-HTTP-Method-Override')) {
                    throw new WireError('invalid_project_route', 403, 'Secure project route required.');
                }
                $call = $protocol->verifyRequest($raw, $operation);
                if ($call->context->issuerCell !== 'crm' || $call->context->audienceCell !== 'messenger') {
                    throw new WireError('forbidden_issuer', 403, 'Project commands require CRM.');
                }
            } catch (WireError $error) {
                $rejected = $protocol->rejectRequest($raw, $error);
                throw new HttpResponseException(new Response($rejected->body, $rejected->status, $rejected->headers));
            }
            $request->attributes->set(WireCall::class, $call);
            $request->attributes->set(WireProtocol::class, $protocol);

            return ['protocol' => $protocol, 'operation' => $operation];
        }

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

    private static function wireProtocol(Application $app, bool $requireReadReplayProtection, bool $sharedNonce = false): WireProtocol
    {
        $dir = $app->make('config')->get('messenger.wire_key_directory');
        if (!is_string($dir) || $dir === '') {
            $dir = (string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire');
        }

        return new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', self::CELLS, 'central', 'Context-Sig', 'company_id', 'company_mode'),
            new MountedWireKeys(new FileSecrets($dir)),
            nonceStore: $sharedNonce ? $app->make(EntityDiscussionNonceStore::class) : null,
            requireReadReplayProtection: $requireReadReplayProtection,
        );
    }
}
