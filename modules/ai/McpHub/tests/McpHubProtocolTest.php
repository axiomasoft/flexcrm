<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Contracts\McpQuotaRepository;
use FlexCrm\Modules\McpHub\Contracts\McpToolContributor;
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Contracts\PrincipalAuthority;
use FlexCrm\Modules\McpHub\Contracts\ToolDescriptor;
use FlexCrm\Modules\McpHub\Contracts\ToolResult;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubBindings;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubServiceProvider;
use FlexCrm\Modules\McpHub\Infrastructure\McpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\McpWireClient;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

final class McpHubProtocolTest extends TestCase
{
    private const string PRIMARY = '2026-07-28';
    private const string LEGACY = '2025-11-25';
    private const string RESOURCE = 'https://ai.example.test/mcp/v1';
    private const string METADATA = 'https://ai.example.test/.well-known/oauth-protected-resource';
    private const string ORIGIN = 'https://client.example.test';
    private const string ISSUER = 'https://identity.example.test';
    private const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
    private const string ID = '018f8712-12a6-7340-8d15-c206c35e8887';
    private const array CRM_READS = [
        'sales_get_entity_card', 'sales_list_timeline', 'sales_get_pipeline_analytics', 'sales_search_deals', 'sales_find_duplicates',
    ];
    private Application $app;
    private Router $router;
    private string $keypair;
    private object $authority;
    private object $invoker;

    protected function setUp(): void
    {
        $base = dirname(__DIR__, 4).'/apps/ai';
        $this->app = new Application($base);
        $this->app->instance('events', new Dispatcher($this->app));
        $this->app->instance('files', new Filesystem());
        $config = require $base.'/config/knowkit.php';
        $this->keypair = sodium_crypto_sign_keypair();
        $config['mcp_bridge'] = array_replace($config['mcp_bridge'], [
            'issuer' => self::ISSUER, 'origins' => [self::ORIGIN],
            'public_keys' => ['test' => base64_encode(sodium_crypto_sign_publickey($this->keypair))],
            'resource_url' => self::RESOURCE, 'resource_metadata_url' => self::METADATA,
        ]);
        $this->app->instance('config', new Repository(['knowkit' => $config]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->router = $this->app->make('router');

        self::assertContains(McpHubServiceProvider::class, require $base.'/bootstrap/providers.php');
        $provider = new McpHubServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->authority = new class implements PrincipalAuthority {
            public int $calls = 0;
            public bool $allowed = true;
            public function permits(McpCallContext $context): bool { ++$this->calls; return $this->allowed; }
        };
        $this->invoker = new class implements OperationInvoker {
            public int $calls = 0;
            public ?McpCallContext $context = null;
            public function supports(ToolDescriptor $tool): bool
            {
                return in_array($tool->name, ['sales_get_entity_card', 'sales_list_timeline', 'sales_get_pipeline_analytics',
                    'sales_search_deals', 'sales_find_duplicates', 'sales_move_deal_stage'], true)
                    || str_starts_with($tool->name, 'kb_')
                    || str_starts_with($tool->name, 'knowledge_');
            }
            public function invoke(McpCallContext $context, ToolDescriptor $tool, stdClass $arguments): ToolResult
            {
                ++$this->calls;
                $this->context = $context;

                return new ToolResult((object) ['received' => $arguments, 'context' => [(object) ['accountId' => 'hidden'], ['actor_id' => 'hidden']]], inputRequired: $tool->name === 'sales_move_deal_stage');
            }
        };
        $this->app->instance(McpQuotaRepository::class, new class implements McpQuotaRepository {
            public function admit(McpPrincipal $principal, bool $isToolCall): ?int { return null; }
        });
        $this->app->instance(PrincipalAuthority::class, $this->authority);
        $this->app->instance(OperationInvoker::class, $this->invoker);
        $this->app->bind('test.catalog', static fn () => new class implements McpToolContributor {
            public function descriptors(): iterable
            {
                yield (object) [
                    'name' => 'kb_search_chunks', 'description' => 'Find available knowledge chunks in the active company.',
                    'risk_class' => 'read', 'required_capability' => 'kb.chunks.view',
                    'input_schema' => (object) [
                        'type' => 'object', 'additionalProperties' => false,
                        'properties' => (object) ['filter' => (object) [
                            'type' => 'object', 'additionalProperties' => false,
                            'properties' => (object) ['limit' => (object) ['type' => 'integer']],
                        ]],
                    ],
                ];
            }
        });
        $this->app->tag('test.catalog', McpHubBindings::TOOL_SLOT);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        $this->app->flush();
    }

    public function testPostOnlyDiscoveryAndLegacyInitialize(): void
    {
        $discovery = $this->post('server/discover');
        self::assertSame(200, $discovery->getStatusCode());
        self::assertFalse($discovery->headers->has('Mcp-Session-Id'));
        $result = $this->json($discovery)['result'];
        self::assertSame('global', $result['cacheScope']);
        self::assertSame('complete', $result['resultType']);
        self::assertSame([self::PRIMARY, self::LEGACY], $result['supportedProtocolVersions']);
        self::assertArrayNotHasKey('tools', $result);

        $legacy = $this->post('initialize', ['protocolVersion' => self::LEGACY], [
            'MCP-Protocol-Version' => self::LEGACY, 'Mcp-Method' => null,
        ]);
        self::assertSame(200, $legacy->getStatusCode());
        self::assertSame('true', $legacy->headers->get('Deprecation'));
        self::assertNotNull($legacy->headers->get('Sunset'));
        self::assertFalse($legacy->headers->has('Mcp-Session-Id'));
        self::assertSame(-32602, $this->json($this->post('tools/list', headers: ['MCP-Protocol-Version' => '2026-03-26']))['error']['code']);

        $this->expectException(MethodNotAllowedHttpException::class);
        $this->router->dispatch(Request::create('/mcp/v1', 'GET'));
    }

    public function testHeaderSpoofingStopsBeforeAuthorityOrInvoker(): void
    {
        foreach ([
            [],
            ['Mcp-Method' => 'tools/list', 'Mcp-Name' => 'sales_get_entity_card'],
            ['Mcp-Name' => 'sales_list_timeline'],
        ] as $headers) {
            $response = $this->post('tools/call', ['name' => 'sales_get_entity_card'], $headers);
            self::assertSame(400, $response->getStatusCode());
            self::assertSame(-32020, $this->json($response)['error']['code']);
            self::assertSame(1, $this->json($response)['id']);
        }
        self::assertSame(0, $this->authority->calls);
        self::assertSame(0, $this->invoker->calls);
    }

    public function testAuthorizationAndOriginFailClosed(): void
    {
        $wrongOrigin = $this->post('tools/list', headers: ['Origin' => 'https://untrusted.example.test']);
        self::assertSame(403, $wrongOrigin->getStatusCode());

        foreach ([
            ['aud' => self::RESOURCE.'/readonly'],
            ['iss' => 'https://another.example.test'],
            ['active_role_id' => null],
            ['actor_kind' => 'agent', 'act' => ['sub' => self::ID], 'delegation_run_id' => self::ID],
        ] as $claims) {
            $response = $this->post('tools/list', claims: $claims);
            self::assertSame(401, $response->getStatusCode());
            self::assertSame('Bearer resource_metadata="'.self::METADATA.'"', $response->headers->get('WWW-Authenticate'));
        }
        self::assertSame(0, $this->authority->calls);
        self::assertSame(0, $this->invoker->calls);
    }

    #[Group('redis')]
    public function testRedisHourlyLimitBlocksWireAfterTheThousandthAdmission(): void
    {
        $redis = new RedisManager($this->app, (string) env('REDIS_CLIENT', 'phpredis'), ['default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ]]);
        $this->app->instance(Factory::class, $redis);
        $this->app->forgetInstance(McpQuotaRepository::class);
        $quota = $this->app->make(McpQuotaRepository::class);
        $transport = $this->useProductionWire(new WireOperation(
            'sales.entities.get_card', 'POST', '/internal/v1/sales/entities/get-card', mutation: false,
        ));

        $account = (string) Str::uuid7();
        $claims = ['account_id' => $account, 'aud' => self::RESOURCE];
        $principal = $this->app->make(McpScopeAuthenticator::class)->authenticate(
            self::ORIGIN, 'Bearer '.$this->token($claims), self::RESOURCE, time(),
        );
        $connection = $redis->connection('default');
        $connection->ping();

        try {
            for ($call = 1; $call < 1000; ++$call) {
                self::assertNull($quota->admit($principal, isToolCall: true), 'Admission '.$call);
            }
            $arguments = ['entityType' => 'deal', 'entityId' => self::ID];
            $lastAllowed = $this->call('sales_get_entity_card', $arguments, $claims);
            self::assertSame(200, $lastAllowed->getStatusCode(), (string) $lastAllowed->getContent());
            self::assertFalse($this->json($lastAllowed)['result']['isError']);
            self::assertCount(1, $transport->calls);

            $limited = $this->call('sales_get_entity_card', $arguments, $claims);
            self::assertSame(429, $limited->getStatusCode(), (string) $limited->getContent());
            self::assertSame('rate_limit_exceeded', $this->json($limited)['code']);
            self::assertSame('application/problem+json', $limited->headers->get('Content-Type'));
            $retry = $limited->headers->get('Retry-After');
            self::assertNotNull($retry);
            self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $retry);
            self::assertLessThanOrEqual(3600, (int) $retry);
            self::assertSame(1, $this->authority->calls);
            self::assertCount(1, $transport->calls);
        } finally {
            $tag = 'flexcrm:mcp:{'.$account.'}';
            $actor = hash('sha256', 'user:'.self::ID.':');
            $connection->del(
                $tag.':ai.mcp_calls_per_hour', $tag.':'.$actor.':ai.mcp_calls_per_hour',
                $tag.':ai.tool_calls_per_day', $tag.':'.$actor.':ai.tool_calls_per_day',
            );
        }
    }

    public function testPrimaryAndLegacyCallsShareTheInvokerAndPropagateDeadline(): void
    {
        $params = ['name' => 'sales_get_entity_card', 'arguments' => ['entityType' => 'deal', 'entityId' => self::ID]];
        $primary = $this->call($params['name'], $params['arguments']);
        $legacy = $this->post('tools/call', $params, ['MCP-Protocol-Version' => self::LEGACY, 'Mcp-Method' => null]);
        foreach ([$primary, $legacy] as $response) {
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertFalse($response->headers->has('Mcp-Session-Id'));
            self::assertSame('complete', $this->json($response)['result']['resultType']);
        }
        self::assertSame(2, $this->invoker->calls);
        self::assertSame(self::TRACE, $this->invoker->context->traceparent);
        self::assertGreaterThan(0, $this->invoker->context->deadline->remainingMs());
        self::assertLessThanOrEqual(2000, $this->invoker->context->deadline->remainingMs());
    }

    #[DataProvider('unsafeArguments')]
    public function testRejectsUnsafeArgumentsBeforeInvocation(array $arguments, int $status, string $reason): void
    {
        $response = $this->call('kb_search_chunks', $arguments);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame(-32602, $this->json($response)['error']['code']);
        self::assertSame($reason, $this->json($response)['error']['message']);
        self::assertSame(0, $this->invoker->calls);
    }

    public static function unsafeArguments(): iterable
    {
        yield 'company ID' => [['companyId' => self::ID], 400, 'boundary_parameter_forbidden'];
        yield 'nested company ID' => [['filter' => (object) ['CoMpAnY_iD' => self::ID]], 400, 'boundary_parameter_forbidden'];
        yield 'active role ID' => [['activeRoleId' => self::ID], 400, 'boundary_parameter_forbidden'];
        yield 'nested grants' => [['filter' => [(object) ['grants' => []]]], 400, 'boundary_parameter_forbidden'];
        yield 'float' => [['filter' => (object) ['limit' => 12.34]], 422, 'non_integer_number'];
        yield 'integral float' => [['filter' => (object) ['limit' => 12.0]], 422, 'non_integer_number'];
    }

    public function testFilteredDiscoveryAndStaleDeferredHash(): void
    {
        $list = $this->post('tools/list');
        self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        $pinned = $this->json($list)['result'];
        self::assertSame('principal', $pinned['cacheScope']);
        self::assertSame(30_000, $pinned['ttlMs']);
        self::assertCount(8, $pinned['tools']);
        $disabled = $this->post('tools/list', claims: ['tariff_features' => []]);
        self::assertSame([], $this->json($disabled)['result']['tools']);
        $names = array_column($pinned['tools'], 'name');
        self::assertSame($names, array_values(array_unique($names)));
        $sorted = $names;
        sort($sorted);
        self::assertSame($sorted, $names);
        self::assertStringNotContainsString('kb_search_chunks', (string) $list->getContent());
        $deferred = $this->json($this->post('tools/list', path: '/mcp/v1?mode=full_deferred'))['result']['tools'];
        self::assertSame($pinned['tools'], array_slice($deferred, 0, 8));
        self::assertSame('kb_search_chunks', $deferred[8]['name']);
        self::assertTrue($deferred[8]['defer_loading']);
        self::assertArrayNotHasKey('cache_control', $deferred[8]);

        $search = $this->call('flex_discover_tools', ['query' => 'move deal']);
        self::assertSame([], $this->json($search)['result']['structuredContent']['tools']);
        $allowedSearch = $this->call('flex_discover_tools', ['query' => 'move deal'], ['tariff_features' => ['ai.mcp.enabled', 'sales.core.enabled', 'sales.analytics.enabled', 'sales.pipelines.enabled']]);
        self::assertSame('sales_move_deal_stage', $this->json($allowedSearch)['result']['structuredContent']['tools'][0]['name']);
        $restricted = $this->call('flex_discover_tools', ['query' => 'move deal'], [
            'tariff_features' => ['ai.mcp.enabled', 'sales.core.enabled', 'sales.analytics.enabled', 'sales.pipelines.enabled'], 'active_role_slug' => 'accountant',
            'active_role_capabilities' => ['ai.mcp.discover'],
        ]);
        self::assertSame([], $this->json($restricted)['result']['structuredContent']['tools']);

        $descriptor = $this->json($this->call('flex_describe_tool', ['wire_name' => 'kb_search_chunks']))['result']['structuredContent'];
        $input = ['wire_name' => 'kb_search_chunks', 'contract_hash' => 'sha-256:'.str_repeat('0', 64), 'arguments' => '{"filter":{}}'];
        $stale = $this->call('flex_invoke_deferred', $input);
        self::assertSame(400, $stale->getStatusCode());
        self::assertSame('stale_contract_hash', $this->json($stale)['error']['message']);
        self::assertSame(0, $this->invoker->calls);
        $input['contract_hash'] = $descriptor['_meta']['ru.axioma.flexcrm/contractHash'];
        $invoked = $this->call('flex_invoke_deferred', $input);
        self::assertSame(200, $invoked->getStatusCode(), (string) $invoked->getContent());
        self::assertSame(1, $this->invoker->calls);
        self::assertStringContainsString('"filter":{}', (string) $invoked->getContent());
        self::assertStringNotContainsString('accountId', (string) $invoked->getContent());
        self::assertStringNotContainsString('actor_id', (string) $invoked->getContent());
        self::assertSame($list->getContent(), $this->post('tools/list')->getContent());
    }

    public function testReadOnlyToolsetAndMultiRoundToolResult(): void
    {
        $claims = ['tariff_features' => ['ai.mcp.enabled', 'sales.core.enabled', 'sales.analytics.enabled', 'sales.pipelines.enabled']];
        $readonly = $this->post('tools/list', path: '/mcp/v1/readonly', claims: $claims);
        self::assertSame(200, $readonly->getStatusCode());
        self::assertSame(['read'], array_values(array_unique(array_column($this->json($readonly)['result']['tools'], 'riskClass'))));
        $toolset = $this->post('tools/list', path: '/mcp/v1/toolset/kb');
        self::assertSame(['kb_search_chunks'], array_column($this->json($toolset)['result']['tools'], 'name'));

        $arguments = ['dealId' => self::ID, 'expectedVersion' => 1, 'targetStageId' => self::ID];
        $denied = $this->call('sales_move_deal_stage', $arguments);
        $unknown = $this->call('sales_invented_tool', $arguments);
        self::assertSame($denied->getContent(), $unknown->getContent());
        self::assertTrue($this->json($denied)['result']['isError']);
        $preview = $this->call('sales_move_deal_stage', $arguments, $claims);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getContent());
        self::assertSame('input_required', $this->json($preview)['result']['resultType']);
        self::assertSame(1, $this->invoker->calls);
    }

    public function testEachRoleMustAllowProgressiveDiscovery(): void
    {
        foreach (['agent_capabilities', 'active_role_capabilities'] as $roleClaim) {
            $claims = [$roleClaim => ['sales.entity.view', 'sales.deal.view']];
            $list = $this->json($this->post('tools/list', claims: $claims));
            self::assertContains('sales_get_entity_card', array_column($list['result']['tools'], 'name'));
            foreach ([
                'flex_discover_tools' => ['query' => 'sales'],
                'flex_describe_tool' => ['wire_name' => 'sales_get_entity_card'],
                'flex_invoke_deferred' => [
                    'wire_name' => 'sales_get_entity_card', 'contract_hash' => 'sha-256:'.str_repeat('0', 64), 'arguments' => '{}',
                ],
            ] as $tool => $arguments) {
                self::assertNotContains($tool, array_column($list['result']['tools'], 'name'));
                $response = $this->json($this->call($tool, $arguments, $claims));
                self::assertTrue($response['result']['isError']);
                self::assertSame('tool_unavailable', $response['result']['structuredContent']['code']);
            }
        }
        self::assertSame(0, $this->invoker->calls);
    }

    public function testToolsetCannotReturnMoreThanTwentyFiveSchemas(): void
    {
        $names = [];
        for ($i = 1; $i <= 27; ++$i) {
            $names[] = 'kb_find_item_'.$i;
        }
        $this->app->bind('test.more-schemas', static fn () => new class($names) implements McpToolContributor {
            public function __construct(private readonly array $names) {}

            public function descriptors(): iterable
            {
                foreach ($this->names as $name) {
                    yield (object) [
                        'name' => $name, 'description' => 'Find an authorized catalog item by its identifier.',
                        'risk_class' => 'read', 'required_capability' => 'kb.chunks.view',
                        'input_schema' => (object) [
                            'type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass(),
                        ],
                    ];
                }
            }
        });
        $this->app->tag('test.more-schemas', McpHubBindings::TOOL_SLOT);
        $result = $this->json($this->post('tools/list', path: '/mcp/v1/toolset/kb', claims: ['tool_allowlist' => $names]))['result'];
        self::assertCount(25, $result['tools']);
        self::assertSame('principal', $result['cacheScope']);
    }

    public function testDeferredWriteUsesProductionBindingsAndRequiresSignedConfirmation(): void
    {
        $transport = $this->useProductionWire(new WireOperation(
            'sales.deal.move_stage', 'POST', '/internal/v1/sales/deals/move-stage',
        ));
        $claims = ['tariff_features' => ['ai.mcp.enabled', 'sales.core.enabled', 'sales.analytics.enabled', 'sales.pipelines.enabled']];
        $list = $this->json($this->post('tools/list', path: '/mcp/v1?mode=full_deferred', claims: $claims));
        $tools = array_column($list['result']['tools'], null, 'name');
        $tool = $tools['sales_move_deal_stage'];
        self::assertTrue($tool['defer_loading']);
        $search = $this->json($this->call('flex_discover_tools', ['query' => 'move deal'], $claims));
        self::assertSame(['sales_move_deal_stage'], array_column($search['result']['structuredContent']['tools'], 'name'));

        $arguments = ['dealId' => self::ID, 'expectedVersion' => 1, 'targetStageId' => self::ID];
        $input = [
            'wire_name' => 'sales_move_deal_stage',
            'contract_hash' => $tool['_meta']['ru.axioma.flexcrm/contractHash'],
            'arguments' => json_encode($arguments, JSON_THROW_ON_ERROR),
        ];
        $preview = $this->json($this->call('flex_invoke_deferred', $input, $claims))['result'];
        self::assertSame('input_required', $preview['resultType']);
        self::assertSame('confirmation_required', $preview['structuredContent']['code']);
        self::assertCount(0, $transport->calls);

        $claims['tool_confirmation'] = [
            'tool_name' => 'sales_move_deal_stage',
            'contract_hash' => $input['contract_hash'],
            'arguments_fingerprint' => $preview['structuredContent']['arguments_fingerprint'],
            'idempotency_key' => 'at1:test-approval',
        ];
        $changed = $this->json($this->call('sales_move_deal_stage', array_replace($arguments, ['expectedVersion' => 2]), $claims));
        self::assertTrue($changed['result']['isError'], json_encode($changed, JSON_THROW_ON_ERROR));
        self::assertSame('invalid_confirmation', $changed['result']['structuredContent']['code']);
        $unauthorized = $this->json($this->call('flex_invoke_deferred', $input, array_replace($claims, [
            'active_role_capabilities' => ['ai.mcp.discover'],
        ])));
        self::assertSame('tool_unavailable', $unauthorized['result']['structuredContent']['code']);
        self::assertCount(0, $transport->calls);

        $confirmed = $this->json($this->call('flex_invoke_deferred', $input, $claims))['result'];
        self::assertFalse($confirmed['isError']);
        self::assertSame($arguments, $confirmed['structuredContent']);
        self::assertCount(1, $transport->calls);
        self::assertSame('crm', $transport->calls[0]['cell']);
        self::assertSame('at1:test-approval', $transport->calls[0]['request']->header('FlexCrm-Idempotency-Key'));
    }

    private function useProductionWire(WireOperation $operation): ContractDouble
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('test', hash('sha256', $issuerCell, binary: true));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'test' ? $this->signingKey($issuerCell) : null;
            }
        };
        $headers = new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $serverProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'),
            $keys,
            nonceStore: new InMemoryRingNonceStore(),
        );
        $transport = new ContractDouble(new DoubleServer($serverProtocol, $operation));
        $client = new WireClient(new WireProtocol($headers, $keys), $transport, static fn (): array => []);
        $this->app->instance(McpWireClient::class, new McpWireClient($client, $headers));
        $this->app->forgetInstance(OperationInvoker::class);

        return $transport;
    }

    public function testLiveRoleDenialPreventsBothDiscoveryAndInvocation(): void
    {
        $this->authority->allowed = false;
        self::assertSame(401, $this->post('tools/list')->getStatusCode());
        self::assertSame(401, $this->call('sales_get_entity_card')->getStatusCode());
        self::assertSame(2, $this->authority->calls);
        self::assertSame(0, $this->invoker->calls);
    }

    /** @param array<string, mixed> $params @param array<string, string|null> $headers @param array<string, mixed> $claims */
    private function post(string $method, array $params = [], array $headers = [], string $path = '/mcp/v1', array $claims = []): Response
    {
        $claims += ['aud' => self::RESOURCE.substr(explode('?', $path, 2)[0], strlen('/mcp/v1'))];
        $headers += [
            'Authorization' => 'Bearer '.$this->token($claims), 'Origin' => self::ORIGIN,
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => self::PRIMARY, 'Mcp-Method' => $method, 'FlexCrm-Deadline-Remaining-Ms' => '2000',
        ];
        $request = Request::create($path, 'POST', content: json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method,
            'params' => (object) ($params + ['_meta' => (object) ['traceparent' => self::TRACE]]),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach (array_filter($headers, static fn (?string $value): bool => $value !== null) as $name => $value) {
            $request->headers->set($name, $value);
        }

        $this->app->instance('request', $request);

        return $this->router->dispatch($request);
    }

    private function call(string $name, array $arguments = [], array $claims = []): Response
    {
        return $this->post('tools/call', [
            'name' => $name, 'arguments' => (object) $arguments,
        ], ['Mcp-Name' => $name], claims: $claims);
    }

    private function token(array $overrides): string
    {
        $claims = $overrides + [
            'iss' => self::ISSUER, 'sub' => self::ID, 'iat' => time(), 'exp' => time() + 60,
            'actor_kind' => 'user', 'account_id' => self::ID, 'incarnation' => 'one', 'company_id' => self::ID,
            'company_mode' => 'scoped', 'active_role_id' => self::ID, 'active_role_slug' => 'sales',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1,
            'tariff_features' => ['ai.mcp.enabled', 'sales.core.enabled', 'sales.analytics.enabled'],
            'agent_capabilities' => ['ai.mcp.discover', 'sales.entity.view', 'sales.deal.view', 'sales.analytics.view', 'sales.deal.move_stage', 'kb.chunks.view'],
            'active_role_capabilities' => ['ai.mcp.discover', 'sales.entity.view', 'sales.deal.view', 'sales.analytics.view', 'sales.deal.move_stage', 'kb.chunks.view'],
            'tool_allowlist' => [...self::CRM_READS, 'flex_discover_tools', 'flex_describe_tool', 'flex_invoke_deferred',
                'sales_move_deal_stage', 'kb_search_chunks'],
        ];
        $unsigned = self::base64(json_encode(['alg' => 'EdDSA', 'typ' => 'at+jwt', 'kid' => 'test'], JSON_THROW_ON_ERROR))
            .'.'.self::base64(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = sodium_crypto_sign_detached($unsigned, sodium_crypto_sign_secretkey($this->keypair));

        return $unsigned.'.'.self::base64($signature);
    }

    private static function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
