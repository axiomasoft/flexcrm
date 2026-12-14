<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Ai\Feature;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Modules\AgentRuntime\Application\Services\StrictHitlGateAuthorizer;
use FlexCrm\Modules\McpHub\Application\Queries\DescribeToolInput;
use FlexCrm\Modules\McpHub\Application\Queries\DescribeToolQuery;
use FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsInput;
use FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsQuery;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use FlexCrm\Modules\OfficeAiBridge\Domain\Contracts\RealtimeBroker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisLuaThreePhaseCircuitBreaker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisStreamsReverbBroker;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Contracts\Redis\Connection as RedisConnection;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class E2eMcpDiscoveryAnd5dRevocationTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string REQUESTER_ID = '01950000-0000-7000-8000-000000000011';
    private const string APPROVER_ID = '01950000-0000-7000-8000-000000000022';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000033';
    private const string TARIFF_SNAPSHOT_ID = 'snap-e105-v2';

    #[Test]
    public function progressiveDiscoveryAchievesAtLeast78PercentContextReductionAndHydratesOnDemand(): void
    {
        $registry = $this->loadFull262PlusAifinaRegistry();
        $catalog = new DynamicToolsetCatalog($registry);

        $allTools = $registry->v2Descriptors();
        self::assertCount(270, $allTools); // 262 intra-repo + 8 federated aifina_*

        // Full-access scope across all tools to measure monolithic vs pinned progressive discovery size
        $allSlots = [
            'plan:base', 'addon:collab', 'addon:sheets',
            'app:attendance', 'app:commerce', 'app:construction', 'app:construction_external', 'app:hospitality', 'app:accounting',
        ];
        $allFeatures = array_values(array_unique(array_filter(array_map(
            static fn (array $d): ?string => is_string($d['required_tariff_feature'] ?? null) ? $d['required_tariff_feature'] : null,
            array_values($allTools),
        ))));
        $allCaps = array_values(array_unique(array_merge(...array_map(
            static fn (array $d): array => is_array($d['required_permissions'] ?? null) ? $d['required_permissions'] : [],
            array_values($allTools),
        ))));

        $fullScope = $this->makeScope(
            actorId: self::REQUESTER_ID,
            slots: $allSlots,
            features: $allFeatures,
            seats: ['app:attendance', 'app:commerce', 'app:construction', 'app:construction_external', 'app:hospitality', 'app:accounting'],
            capabilities: $allCaps,
        );

        // Monolithic payload: all 270 schemas loaded upfront
        $monolithicDefinitions = array_map(
            static fn (array $d): array => DynamicToolsetCatalog::toMcpToolDefinition($d),
            array_values($catalog->narrowTools($fullScope)),
        );
        $monolithicBytes = strlen(json_encode($monolithicDefinitions, JSON_THROW_ON_ERROR));

        // Progressive Discovery: 8 Pinned Meta-Tools + compact domain index (`knowkit/context-compilers`)
        $pinnedProfile = $catalog->compileFrozenPinnedProviderProfile($fullScope, 'openai');
        self::assertCount(8, $pinnedProfile['tools']);
        $pinnedBytes = strlen(json_encode([
            'tools' => $pinnedProfile['tools'],
            'developer_block' => $pinnedProfile['developer_block'],
        ], JSON_THROW_ON_ERROR));

        $reductionRatio = 1.0 - ($pinnedBytes / $monolithicBytes);
        self::assertGreaterThanOrEqual(0.78, $reductionRatio, sprintf(
            'Progressive Discovery context compression must be >= 78%% (got %.2f%%: %d vs %d bytes).',
            $reductionRatio * 100.0,
            $pinnedBytes,
            $monolithicBytes,
        ));

        // External tools/list default returns strictly 8 pinned meta-tools
        $transportList = $catalog->listToolsForTransport($fullScope, 'pinned');
        self::assertCount(8, $transportList['tools']);

        // On-demand discovery & description hydrate deferred tool schemas
        $ctx = $this->makeOperationContext();
        $discoverQuery = new DiscoverToolsQuery(
            catalog: $catalog,
            scopeResolver: static fn (): FlexMcpScopeContext => $fullScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );
        $discovered = $discoverQuery->execute(
            new DiscoverToolsInput(query: 'deal', domain: 'sales', limit: 5, provider: 'generic'),
            $ctx,
        );
        self::assertNotEmpty($discovered->tools);

        $anthropicDiscovered = $discoverQuery->execute(
            new DiscoverToolsInput(query: 'deal', domain: 'sales', limit: 5, provider: 'anthropic'),
            $ctx,
        );
        self::assertNotEmpty($anthropicDiscovered->anthropicToolReferences);

        $describeQuery = new DescribeToolQuery(
            catalog: $catalog,
            scopeResolver: static fn (): FlexMcpScopeContext => $fullScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );
        $described = $describeQuery->execute(new DescribeToolInput(toolName: 'sales_move_deal_stage'), $ctx);
        self::assertSame('sales_move_deal_stage', $described->toolName);
        self::assertSame('mutate_hitl', $described->riskMode);
    }

    #[Test]
    public function enforces5dNarrowingAndBlocksCompanyOwnerWithoutPersonalAppSeatOnIfinaAndVerticals(): void
    {
        $registry = $this->loadFull262PlusAifinaRegistry();
        $catalog = new DynamicToolsetCatalog($registry);

        $goldenDealUuid = '01945000-0000-7000-8000-000000000007';
        $goldenOrgId = 'org_01JFX000000000000000000001';
        $goldenCanonicalText = '{"advanceLockApplied":true,"advanceLockRate":"91.80","asOfUtc":"2026-12-14T10:00:00Z","currency":"RUB","dealUuid":"01945000-0000-7000-8000-000000000007","invoicedMinor":"15000000","invoices":[{"docId":"doc_01JFX000000000000000000099","paidMinor":"9000000","status":"partially_paid","totalMinor":"15000000"}],"orgId":"org_01JFX000000000000000000001","outstandingMinor":"6000000","paidMinor":"9000000","schema_version":"aifina.federation.f01_settlement_status.v1","settlementState":"partially_paid"}';
        $goldenRawBody = json_encode((object) [
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => (object) [
                'structuredContent' => json_decode($goldenCanonicalText, false, 64, JSON_THROW_ON_ERROR),
                'content' => [(object) ['type' => 'text', 'text' => $goldenCanonicalText]],
                'isError' => false,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $f01SchemaPath = dirname(__DIR__, 2).'/config/federation/schemas/f01-deal-settlement.v1.schema.json';
        $f01OutputSchema = json_decode((string) file_get_contents($f01SchemaPath), false, 64, JSON_THROW_ON_ERROR);
        $f01LiveDescriptorJson = (new JcsCanonicalizer())->canonicalizeValue((object) [
            '_meta' => (object) [
                'ability' => 'treasury.calendar.read',
                'ai_forbidden' => false,
                'annotations' => (object) [
                    'destructiveHint' => false,
                    'idempotentHint' => true,
                    'openWorldHint' => false,
                    'readOnlyHint' => true,
                ],
                'com.axioma/schemaPin' => 'sha256:e6adf1d68f4777fea030069060fe6992c5764caae20216158598388b3cab603c',
                'dev.agentools/action' => (object) [
                    'confirmation' => 'none',
                    'idempotentCommit' => true,
                    'idempotent_commit' => true,
                    'sideEffect' => 'read',
                    'side_effect' => 'read',
                ],
                'id' => 'F01',
                'tier' => 0,
            ],
            'annotations' => (object) [
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'readOnlyHint' => true,
            ],
            'description' => 'Чтение статуса оплаты счёта, авансов У.Е. `ADVANCE_LOCK` и дебиторки по `dealUuid`',
            'inputSchema' => (object) [
                'additionalProperties' => false,
                'properties' => (object) [
                    'dealUuid' => (object) [
                        'type' => 'string',
                        'x-provenance' => 'llm_free',
                    ],
                ],
                'required' => ['dealUuid'],
                'type' => 'object',
            ],
            'name' => 'aifina_federation_get_deal_settlement_status',
            'outputSchema' => $f01OutputSchema,
            'x-provenance' => 'S03.04',
        ], false);

        $proxyInvocations = 0;
        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyInvocations, $goldenRawBody): array {
                ++$proxyInvocations;

                return [
                    'http_status' => 200,
                    'raw_body' => $goldenRawBody,
                ];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:e105_aifina',
            liveAifinaSchemaProvider: static function (string $toolName) use ($registry, $f01LiveDescriptorJson): string|array|null {
                if ($toolName === 'aifina_federation_get_deal_settlement_status') {
                    return $f01LiveDescriptorJson;
                }
                $d = $registry->v2Descriptor($toolName);
                if ($d === null) {
                    return null;
                }
                /** @var array<string, mixed> $in */
                $in = is_array($d['input_schema'] ?? null) ? $d['input_schema'] : [];

                return [
                    'name' => (string) $d['name'],
                    'description' => (string) $d['description'],
                    'inputSchema' => $in,
                ];
            },
            proxymaHmacSecret: 'e105-proxyma-hmac-secret',
            aifinaTenantOrgResolver: static fn (): string => $goldenOrgId,
            aifinaDealOwnershipChecker: static fn (FlexMcpScopeContext $scope, string $dealUuid): bool => $dealUuid === $goldenDealUuid,
        );

        // company_owner has account slots app:accounting + app:construction_external & capabilities, but NO personal AppSeat
        $ownerWithoutSeat = $this->makeScope(
            actorId: self::REQUESTER_ID,
            slots: ['plan:base', 'app:accounting', 'app:construction', 'app:construction_external'],
            features: ['ai.mcp.enabled', 'aifina.core.enabled', 'construction.core.enabled'],
            seats: [],
            capabilities: ['ai.mcp.discover', 'treasury.calendar.read', 'aifina.ledger.view', 'construction.sites.view'],
        );

        // D2: 403 access.app_seat_required on aifina_* AND construction_*
        foreach ([
            ['aifina_federation_get_deal_settlement_status', ['dealUuid' => $goldenDealUuid]],
            ['construction_list_sites', []],
        ] as [$toolName, $args]) {
            try {
                $_ = $executor->execute($ownerWithoutSeat, $toolName, $args, 10_000_000_000, 1_000_000_000);
                self::fail("Expected 403 app_seat_required for {$toolName} without personal AppSeat.");
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('access.app_seat_required', $problem->errorCode);
            }
        }
        self::assertSame(0, $proxyInvocations);

        // Grant personal AppSeat app:accounting -> aifina_federation_get_deal_settlement_status succeeds via Proxyma + local aifina.lock.json check
        $ownerWithSeat = $this->makeScope(
            actorId: self::REQUESTER_ID,
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'aifina.core.enabled'],
            seats: ['app:accounting'],
            capabilities: ['ai.mcp.discover', 'treasury.calendar.read', 'aifina.ledger.view'],
        );
        $aifinaResult = $executor->execute(
            $ownerWithSeat,
            'aifina_federation_get_deal_settlement_status',
            ['dealUuid' => $goldenDealUuid],
            10_000_000_000,
            1_000_000_000,
        );
        self::assertSame(1, $proxyInvocations);
        self::assertArrayNotHasKey('structuredContent', $aifinaResult);
        self::assertSame($goldenCanonicalText, $aifinaResult['content'][0]['text']);

        // D4 AgentAllowlist narrowing strictly intersects D1..D3
        $d4NarrowedScope = $this->makeScope(
            actorId: self::REQUESTER_ID,
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'aifina.core.enabled'],
            seats: ['app:accounting'],
            capabilities: ['ai.mcp.discover', 'aifina.ledger.view'],
            agentAllowlist: ['mcp_discover_tools'],
        );
        $narrowed = $catalog->narrowTools($d4NarrowedScope);
        self::assertSame(['mcp_discover_tools'], array_keys($narrowed));
    }

    #[Test]
    public function policyEpochIncrementRevokesOpenConfirmationGateInjectsScopeDeltaAndEmitsListChanged(): void
    {
        $registry = $this->loadFull262PlusAifinaRegistry();
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        /** @var list<array<string, mixed>> $notifications */
        $notifications = [];

        $catalog = new DynamicToolsetCatalog(
            registry: $registry,
            liveAuthzEpochReader: static function () use (&$liveEpochs): array {
                return $liveEpochs;
            },
            mcpNotificationSink: static function (array $notification) use (&$notifications): void {
                $notifications[] = $notification;
            },
        );

        $scopeEpoch1 = $this->makeScope(
            actorId: self::REQUESTER_ID,
            slots: ['plan:base'],
            features: ['ai.mcp.enabled', 'sales.core.enabled'],
            seats: [],
            capabilities: ['ai.mcp.discover', 'sales.deal.move_stage'],
            policyEpoch: 1,
        );

        // Fresh at policy_epoch = 1
        $catalog->assertLiveScopeFresh($scopeEpoch1);

        // Open a ConfirmationGate at policy_epoch = 1
        $now = 1_796_370_000;
        /** @var array<string, array<string, mixed>> $gates */
        $gates = [];
        $confirmationGate = ConfirmationGate::forTwoPhase(
            saveGate: static function (array $record) use (&$gates): void {
                $gates[$record['account_id'].'|'.$record['company_id'].'|'.$record['gate_id']] = $record;
            },
            loadGate: static function (string $acc, string $comp, string $gId) use (&$gates): ?array {
                return $gates[$acc.'|'.$comp.'|'.$gId] ?? null;
            },
            updateGate: static function (string $acc, string $comp, string $gId, array $changes) use (&$gates): void {
                $k = $acc.'|'.$comp.'|'.$gId;
                if (isset($gates[$k])) {
                    $gates[$k] = array_merge($gates[$k], $changes);
                }
            },
            acquireIdempotencyLock: static fn (): bool => true,
            releaseIdempotencyLock: static function (): void {},
            clockUnix: static function () use (&$now): int {
                return $now;
            },
        );

        $gate = $confirmationGate->createGate(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            requesterActorId: self::REQUESTER_ID,
            requesterRoleId: self::ROLE_ID,
            toolName: 'sales_move_deal_stage',
            operationId: 'sales.deals.move_stage',
            ownerCell: 'crm',
            args: ['deal_id' => '01950000-0000-7000-8000-000000000500', 'stage_id' => 'won'],
            hostScopeHash: $scopeEpoch1->hostScopeHash,
            requiredTariffSlot: 'plan:base',
            requiredTariffFeature: 'sales.core.enabled',
            requiredAppSeat: null,
            requiredPermissions: ['sales.deal.move_stage'],
            epochsAtCreate: ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            entityId: '01950000-0000-7000-8000-000000000500',
            expectedEntityVersion: 2,
            diffPreview: ['stage_id' => 'won'],
            confirmationMode: 'always_two_phase',
            fourEyesRequired: true,
            taintEscalated: false,
            ttlSeconds: 300,
        );

        $authorizer = new StrictHitlGateAuthorizer(
            confirmationGate: $confirmationGate,
            liveApproverContextResolver: static function () use (&$liveEpochs): array {
                return [
                    'account_tariff_status' => 'active',
                    'account_tariff_slots' => ['plan:base'],
                    'account_tariff_features' => ['ai.mcp.enabled', 'sales.core.enabled'],
                    'approver_app_seats' => [],
                    'approver_role_capabilities' => ['sales.deal.move_stage'],
                    'epochs' => $liveEpochs,
                ];
            },
            wireCommitInvoker: static fn (): array => ['committed' => true],
            actionJournalAppender: static fn (): string => 'journal-1',
            clockUnix: static function () use (&$now): int {
                return $now;
            },
            transactionLevelProbe: static fn (): int => 0,
        );

        // Increment policy_epoch from 1 -> 2
        $liveEpochs['pol'] = 2;

        // 1) DynamicToolsetCatalog injects <scope_delta>, emits notifications/tools/list_changed, and blocks stale scope
        $reconciled = $catalog->reconcileMessagesWithLiveScope($scopeEpoch1, [['role' => 'user', 'content' => 'Continue']]);
        self::assertFalse($reconciled['fresh']);
        self::assertIsString($reconciled['scope_delta']);
        self::assertStringContainsString('<scope_delta>', $reconciled['scope_delta']);
        self::assertNotEmpty($notifications);
        self::assertSame('notifications/tools/list_changed', $notifications[0]['method']);

        try {
            $catalog->assertLiveScopeFresh($scopeEpoch1);
            self::fail('Expected stale policy_epoch to throw 409 mcp.scope_epoch_stale.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('mcp.scope_epoch_stale', $problem->errorCode);
        }

        // 2) Open ConfirmationGate created at policy_epoch = 1 is revoked when policy_epoch = 2
        try {
            $_ = $authorizer->authorizeAndCommit(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                gateId: (string) $gate['gate_id'],
                approverActorId: self::APPROVER_ID,
                approverActiveRoleId: self::ROLE_ID,
                submittedPayloadJcsHash: (string) $gate['payload_jcs_hash'],
                explicitTaintWarningAcknowledged: true,
                deadlineMonotonicNs: 10_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected policy_epoch increment to revoke open ConfirmationGate.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
        }

        // Verify all 5 AI modules are composed via apps/ai/bootstrap/providers.php + FlexCrm\Ai\Providers\AppServiceProvider
        $providersPath = dirname(__DIR__, 4).'/apps/ai/bootstrap/providers.php';
        $providersSource = (string) file_get_contents($providersPath);
        self::assertDoesNotMatchRegularExpression('/\bclass\s+\w+/i', $providersSource, 'providers.php must contain zero class declarations');
        foreach ([
            'ExternalEgressServiceProvider',
            'AgentRuntimeServiceProvider',
            'McpHubServiceProvider',
            'KnowledgeRagServiceProvider',
            'AppServiceProvider',
        ] as $providerClass) {
            self::assertStringContainsString($providerClass, $providersSource);
        }
        $providerList = require $providersPath;
        self::assertIsArray($providerList);
        self::assertContains(\FlexCrm\Ai\Providers\AppServiceProvider::class, $providerList);

        $appProviderSource = (string) file_get_contents(dirname(__DIR__, 4).'/apps/ai/app/Providers/AppServiceProvider.php');
        self::assertStringContainsString('namespace FlexCrm\\Ai\\Providers;', $appProviderSource);
        self::assertStringContainsString('RealtimeBroker::class', $appProviderSource);

        // Verify POST /mcp stateless HTTP controller rejects GET /mcp with 405
        $authKeypair = sodium_crypto_sign_keypair();
        $controller = new McpStreamableHttpController(
            authenticator: new FlexMcpScopeAuthenticator(
                allowedOrigins: ['https://app.flexcrm.ru', 'https://ai.flexcrm.ru'],
                centralEd25519PublicKeys: ['k1' => sodium_crypto_sign_publickey($authKeypair)],
                oauthEd25519PublicKeys: [],
                redisAuthzEpochReader: static function () use (&$liveEpochs): array {
                    return $liveEpochs;
                },
                patWireVerifier: static fn (): ?array => null,
                transactionLevelProbe: static fn (): int => 0,
                clockUnix: static fn (): int => $now,
            ),
            catalog: $catalog,
            executor: new WireOperationMcpExecutor($catalog),
        );
        self::assertSame(405, $controller->rejectGetWith405()->getStatusCode());
    }

    #[Test]
    public function appServiceProviderComposesRealtimeBrokerWithExclusiveXrangeCursorAndFailClosedConfig(): void
    {
        $providers = require dirname(__DIR__, 4).'/apps/ai/bootstrap/providers.php';
        self::assertContains(\FlexCrm\Ai\Providers\AppServiceProvider::class, $providers);

        /** @var list<array{method: string, parameters: array<int|string, mixed>}> $redisCommands */
        $redisCommands = [];
        $redisConn = new class($redisCommands) implements RedisConnection {
            /** @param list<array{method: string, parameters: array<int|string, mixed>}> $commands */
            public function __construct(private array &$commands) {}

            public function subscribe($channels, \Closure $callback): void {}

            public function psubscribe($channels, \Closure $callback): void {}

            public function command($method, array $parameters = []): mixed
            {
                $this->commands[] = ['method' => (string) $method, 'parameters' => $parameters];
                if (strtoupper((string) $method) === 'XRANGE') {
                    return [
                        '1700000000001-0' => [
                            'event' => 'office.suggestion.created',
                            'payload' => json_encode(['text' => 'Decoded payload', 'cursor_seq' => 2], JSON_THROW_ON_ERROR),
                        ],
                    ];
                }

                return 'closed';
            }
        };
        $redisFactory = new class($redisConn) implements RedisFactory {
            public function __construct(private readonly RedisConnection $conn) {}

            public function connection($name = null): RedisConnection
            {
                return $this->conn;
            }
        };

        $dbConn = $this->createStub(ConnectionInterface::class);
        $dbConn->method('transactionLevel')->willReturn(0);
        $dbManager = $this->createStub(DatabaseManager::class);
        $dbManager->method('connection')->willReturn($dbConn);

        $config = new class(['vaulter-ai.reverb.origin' => 'http://reverb:8081']) implements ConfigContract {
            /** @param array<string, mixed> $items */
            public function __construct(private array $items) {}

            public function has($key): bool
            {
                return array_key_exists((string) $key, $this->items);
            }

            public function get($key, $default = null): mixed
            {
                return $this->items[(string) $key] ?? $default;
            }

            public function all(): array
            {
                return $this->items;
            }

            public function set($key, $value = null): void
            {
                if (is_array($key)) {
                    foreach ($key as $k => $v) {
                        $this->items[(string) $k] = $v;
                    }

                    return;
                }
                $this->items[(string) $key] = $value;
            }

            public function prepend($key, $value): void {}

            public function push($key, $value): void {}
        };
        /** @var array<string, mixed> $bindings */
        $bindings = [
            RedisFactory::class => static fn (): RedisFactory => $redisFactory,
            DatabaseManager::class => static fn (): DatabaseManager => $dbManager,
            HttpFactory::class => static fn (): HttpFactory => new HttpFactory(),
            ConfigContract::class => static fn (): ConfigContract => $config,
        ];
        $app = $this->createStub(ApplicationContract::class);
        $app->method('bind')->willReturnCallback(static function (string $abstract, mixed $concrete) use (&$bindings): void {
            $bindings[$abstract] = $concrete;
        });
        $app->method('make')->willReturnCallback(static function (string $abstract) use (&$bindings, $app): mixed {
            $entry = $bindings[$abstract] ?? null;

            return $entry instanceof \Closure ? $entry($app) : $entry;
        });

        $provider = new \FlexCrm\Ai\Providers\AppServiceProvider($app);
        $provider->register();

        self::assertInstanceOf(RedisLuaThreePhaseCircuitBreaker::class, $app->make(RedisLuaThreePhaseCircuitBreaker::class));

        // 1. Missing Reverb credentials must fail closed (zero hardcoded fallback secrets)
        try {
            $_ = $app->make(RealtimeBroker::class);
            self::fail('Expected missing vaulter-ai.reverb credentials to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('office_ai.invalid_reverb_config', $problem->errorCode);
        }

        // 2. With valid ConfigRepository credentials, readSinceCursor uses '-' for 0-0 and '(' . $cursor otherwise, decoding JSON payloads
        $config->set([
            'vaulter-ai.reverb.origin' => 'http://reverb:8081',
            'vaulter-ai.reverb.app_id' => 'test-reverb-app',
            'vaulter-ai.reverb.key' => 'test-reverb-key',
            'vaulter-ai.reverb.secret' => 'test-reverb-secret',
        ]);
        $broker = $app->make(RealtimeBroker::class);
        self::assertInstanceOf(RedisStreamsReverbBroker::class, $broker);

        $initial = $broker->readSinceCursor(self::ACCOUNT_ID, '01950000-0000-7000-8000-000000000044', '0-0', 50);
        $after = $broker->readSinceCursor(self::ACCOUNT_ID, '01950000-0000-7000-8000-000000000044', '1700000000000-0', 50);

        self::assertCount(2, $redisCommands);
        self::assertSame('XRANGE', $redisCommands[0]['method']);
        self::assertSame('-', $redisCommands[0]['parameters'][1]);
        self::assertSame('XRANGE', $redisCommands[1]['method']);
        self::assertSame('(1700000000000-0', $redisCommands[1]['parameters'][1]);

        self::assertSame([[
            'cursor' => '1700000000001-0',
            'event_type' => 'office.suggestion.created',
            'payload' => ['text' => 'Decoded payload', 'cursor_seq' => 2],
        ]], $after);
        self::assertSame('Decoded payload', $initial[0]['payload']['text']);

        // 3. PhpRedisConnection path must use ext-redis eval($script, int $numKeys, ...), xAdd(..., int 1000, true), and xRange(..., int $limit)
        /** @var list<array{method: string, args: list<mixed>}> $phpRedisCalls */
        $phpRedisCalls = [];
        $phpRedisConn = new class($phpRedisCalls) extends PhpRedisConnection {
            /** @param list<array{method: string, args: list<mixed>}> $calls */
            public function __construct(private array &$calls) {}

            public function eval($script, $numberOfKeys, ...$arguments): mixed
            {
                $this->calls[] = ['method' => 'eval', 'args' => [$script, $numberOfKeys, ...$arguments]];

                return 'closed';
            }

            public function command($method, array $parameters = []): mixed
            {
                $this->calls[] = ['method' => (string) $method, 'args' => array_values($parameters)];
                if ($method === 'xRange') {
                    return [
                        '1700000000002-0' => [
                            'event' => 'office.suggestion.created',
                            'payload' => json_encode(['text' => 'PhpRedis payload', 'cursor_seq' => 3], JSON_THROW_ON_ERROR),
                        ],
                    ];
                }
                if ($method === 'xAdd') {
                    return '1700000000003-0';
                }

                return 'closed';
            }
        };
        $phpRedisFactory = new class($phpRedisConn) implements RedisFactory {
            public function __construct(private readonly RedisConnection $conn) {}

            public function connection($name = null): RedisConnection
            {
                return $this->conn;
            }
        };
        $httpFactory = new HttpFactory();

        $bindings[RedisFactory::class] = static fn (): RedisFactory => $phpRedisFactory;
        $bindings[HttpFactory::class] = static fn (): HttpFactory => $httpFactory;

        $phpBroker = $app->make(RealtimeBroker::class);
        self::assertInstanceOf(RedisStreamsReverbBroker::class, $phpBroker);

        $sessionId = '01950000-0000-7000-8000-000000000044';
        try {
            $_ = $phpBroker->publish(self::ACCOUNT_ID, $sessionId, 'office.suggestion.created', ['text' => 'PhpRedis payload']);
        } catch (DomainProblem) {
            // Reverb :8081 is offline in unit/feature isolation; xAdd + Lua eval already ran before HTTP dispatch.
        }
        $phpEntries = $phpBroker->readSinceCursor(self::ACCOUNT_ID, $sessionId, '1700000000000-0', 50);

        $xAddCalls = array_values(array_filter($phpRedisCalls, static fn (array $c): bool => $c['method'] === 'xAdd'));
        $evalCalls = array_values(array_filter($phpRedisCalls, static fn (array $c): bool => $c['method'] === 'eval'));
        $xRangeCalls = array_values(array_filter($phpRedisCalls, static fn (array $c): bool => $c['method'] === 'xRange'));

        self::assertCount(1, $xAddCalls);
        self::assertCount(5, $xAddCalls[0]['args']);
        self::assertSame('*', $xAddCalls[0]['args'][1]);
        self::assertIsArray($xAddCalls[0]['args'][2]);
        self::assertSame('office.suggestion.created', $xAddCalls[0]['args'][2]['event']);
        self::assertSame(1000, $xAddCalls[0]['args'][3]);
        self::assertTrue($xAddCalls[0]['args'][4]);

        self::assertNotEmpty($evalCalls);
        self::assertIsString($evalCalls[0]['args'][0]);
        self::assertSame(1, $evalCalls[0]['args'][1]);
        self::assertIsString($evalCalls[0]['args'][2]);

        self::assertCount(1, $xRangeCalls);
        self::assertCount(4, $xRangeCalls[0]['args']);
        self::assertSame('(1700000000000-0', $xRangeCalls[0]['args'][1]);
        self::assertSame('+', $xRangeCalls[0]['args'][2]);
        self::assertSame(50, $xRangeCalls[0]['args'][3]);

        self::assertSame('PhpRedis payload', $phpEntries[0]['payload']['text']);
    }

    private function loadFull262PlusAifinaRegistry(): CanonicalToolRegistry
    {
        $root = dirname(__DIR__, 4);
        $jcs = new JcsCanonicalizer();
        $canonicalJson = new class($jcs) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $canonicalJson);

        foreach (['ai', 'central', 'crm', 'files', 'messenger', 'feed'] as $cell) {
            $raw = (string) file_get_contents($root.'/contracts/'.$cell.'/mcp-tools.json');
            $_ = StreamingJsonLexer::scan($raw, true);
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            foreach ($decoded->tools as $toolObj) {
                $registry->register($toolObj);
            }
        }

        foreach (CanonicalToolRegistry::canonicalAifinaProxyTools() as $aifinaTool) {
            $registry->registerArrayDescriptor($aifinaTool);
        }

        return $registry;
    }

    /**
     * @param list<string> $slots
     * @param list<string> $features
     * @param list<string> $seats
     * @param list<string> $capabilities
     * @param ?list<string> $agentAllowlist
     */
    private function makeScope(
        string $actorId,
        array $slots,
        array $features,
        array $seats,
        array $capabilities,
        ?array $agentAllowlist = null,
        int $policyEpoch = 1,
    ): FlexMcpScopeContext {
        $hostScopeHash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            actorId: $actorId,
            activeRoleId: self::ROLE_ID,
            userAppSeats: $seats,
            tariffSnapshotId: self::TARIFF_SNAPSHOT_ID,
            policyEpoch: $policyEpoch,
            roleEpoch: 1,
            appSeatEpoch: 1,
        );

        return new FlexMcpScopeContext(
            accountId: self::ACCOUNT_ID,
            tenantDbName: 'acc_01950000000070008000000000000001',
            companyId: self::COMPANY_ID,
            actorId: $actorId,
            activeRoleId: self::ROLE_ID,
            accountTariffSlots: $slots,
            accountTariffFeatures: $features,
            userAppSeats: $seats,
            activeRoleCapabilities: $capabilities,
            agentAllowlist: $agentAllowlist,
            revocationEpoch: 1,
            policyEpoch: $policyEpoch,
            roleEpoch: 1,
            appSeatEpoch: 1,
            tariffSnapshotId: self::TARIFF_SNAPSHOT_ID,
            hostScopeHash: $hostScopeHash,
            authTransport: 'ed25519_assertion',
        );
    }

    private function makeOperationContext(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'scoped',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::REQUESTER_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000999'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 10_000_000_000,
            channel: 'mcp',
        );
    }
}
