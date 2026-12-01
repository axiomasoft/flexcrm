<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Presentation;

use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Application\Actions\InvokeToolAction;
use FlexCrm\Modules\McpHub\Application\Services\AuthorizedToolCatalog;
use FlexCrm\Modules\McpHub\Application\Services\PromptCacheCompiler;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\McpQuotaRepository;
use FlexCrm\Modules\McpHub\Contracts\PrincipalAuthority;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Infrastructure\KnowKit\KnowKitServerFactory;
use FlexCrm\Modules\McpHub\Infrastructure\KnowKit\KnowKitToolAdapter;
use FlexCrm\Modules\McpHub\Infrastructure\KnowKit\RequestToolSlot;
use FlexCrm\Modules\McpHub\Infrastructure\McpScopeAuthenticator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class McpController
{
    public function __construct(
        private McpScopeAuthenticator $authenticator,
        private McpQuotaRepository $quota,
        private PrincipalAuthority $authority,
        private AuthorizedToolCatalog $catalog,
        private PromptCacheCompiler $compiler,
        private InvokeToolAction $invoke,
        private ToolSchemaValidator $validator,
        private KnowKitServerFactory $server,
        private CanonicalJson $jcs,
        private Repository $config,
    ) {}

    public function __invoke(Request $http): Response
    {
        $startedAt = (int) hrtime(true);
        $request = null;
        try {
            $revision = McpProtocolRequest::negotiateRevision($http);
            [$modules, $readOnly, $suffix] = $this->route($http);
            $principal = $this->authenticator->authenticate(
                McpProtocolRequest::header($http, 'Origin', new McpFailure('origin_forbidden', 403, -32003)),
                McpProtocolRequest::header($http, 'Authorization', new McpFailure('invalid_access_token', 401, -32001)),
                rtrim((string) $this->config->get('knowkit.mcp_bridge.resource_url'), '/').$suffix,
                time(),
            );
            if (!$http->accepts('application/json')) {
                throw new McpFailure('not_acceptable', 406);
            }
            $request = McpProtocolRequest::fromHttp($http, $this->jcs, $startedAt, $revision);
            $legacy = $request->revision === McpProtocolRequest::LEGACY_PROTOCOL_VERSION;
            $sunset = (string) $this->config->get('knowkit.mcp_bridge.sunset');
            $isCall = $request->method === 'tools/call';
            $retry = $this->quota->admit($principal, $isCall);
            if ($retry !== null) {
                return McpProtocolResponse::quota($retry);
            }

            $context = new McpCallContext($principal, $request->deadline, $request->traceparent);
            $catalogRequest = $isCall || in_array($request->method, ['tools/list', 'resources/list'], true);
            if ($catalogRequest && !$this->authority->permits($context)) {
                throw new McpFailure('invalid_access_token', 401, -32001);
            }
            if ($legacy && $request->method === 'notifications/initialized' && $request->id === null) {
                return new Response('', 202, McpProtocolResponse::legacyHeaders($sunset) + ['Cache-Control' => 'no-store']);
            }
            if (!in_array($request->method, ['server/discover', 'initialize', 'tools/list', 'tools/call', 'resources/list'], true)) {
                throw new McpFailure('method_not_found', 404, -32601);
            }

            $definitions = $adapters = [];
            if ($isCall) {
                $adapters = $this->call($request, $context, $this->catalog->forPrincipal($principal, $readOnly, $modules));
            } elseif ($request->method === 'tools/list') {
                $authorized = $this->catalog->forPrincipal($principal, $readOnly, $modules);
                $definitions = $readOnly || $modules !== []
                    ? array_map(static fn (ToolDescriptor $tool): array => $tool->definition(), array_values(array_slice($authorized, 0, $readOnly ? null : 25)))
                    : $this->compiler->definitions($authorized, $principal->identity->activeRoleSlug, $http->query('mode') === 'full_deferred');
                foreach ($definitions as $definition) {
                    $adapters[] = new KnowKitToolAdapter($authorized[$definition['name']]);
                }
            }

            $reply = $this->server->handle($principal, new RequestToolSlot($adapters), $request->upstreamEnvelope(), $request->headers);

            return McpProtocolResponse::fromUpstream($request, $reply, $definitions, $this->server->ttlMs, $sunset);
        } catch (McpFailure $failure) {
            $headers = [];
            $metadata = (string) $this->config->get('knowkit.mcp_bridge.resource_metadata_url');
            if ($failure->status === 401) {
                $headers['WWW-Authenticate'] = 'Bearer'.(filter_var($metadata, FILTER_VALIDATE_URL) && str_starts_with($metadata, 'https://')
                    && !str_contains($metadata, '"') ? ' resource_metadata="'.$metadata.'"' : '');
            }

            return McpProtocolResponse::failure($failure, $request->id ?? $failure->rpcId, $headers);
        } catch (Throwable) {
            return McpProtocolResponse::failure(new McpFailure('mcp_service_unavailable', 503, -32603), $request?->id);
        }
    }

    /** @return array{list<string>, bool, string} */
    private function route(Request $request): array
    {
        $modules = $request->route('modules');
        if (is_string($modules)) {
            if (preg_match('/\A[a-z][a-z0-9]{1,15}(?:,[a-z][a-z0-9]{1,15}){0,24}\z/', $modules) !== 1) {
                throw new McpFailure('invalid_toolset');
            }

            return [explode(',', $modules), false, '/toolset/'.$modules];
        }
        $readOnly = $request->routeIs('mcp.readonly');

        return [[], $readOnly, $readOnly ? '/readonly' : ''];
    }

    /** @param array<string, ToolDescriptor> $authorized @return list<KnowKitToolAdapter> */
    private function call(McpProtocolRequest $request, McpCallContext $context, array $authorized): array
    {
        $name = $request->params->name ?? null;
        $arguments = property_exists($request->params, 'arguments') ? $request->params->arguments : new stdClass();
        if (!is_string($name) || !preg_match('/\A[a-z][a-z0-9]{1,15}_[a-z][a-z0-9_]{2,47}\z/', $name)
            || !$arguments instanceof stdClass) {
            throw new McpFailure('invalid_tool_arguments');
        }
        $this->validator->assertSafeTree($arguments);

        return isset($authorized[$name]) ? [
            new KnowKitToolAdapter($authorized[$name], fn () => $this->invoke->execute($context, $authorized, $name, $arguments)),
        ] : [];
    }
}
