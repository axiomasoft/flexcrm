<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests\Unit;

use DomainException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\McpHub\Application\Queries\DescribeToolInput;
use FlexCrm\Modules\McpHub\Application\Queries\DescribeToolQuery;
use FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsInput;
use FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsQuery;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusInput;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery;
use FlexCrm\Modules\McpHub\Application\Queries\InvokeDelegatedToolInput;
use FlexCrm\Modules\McpHub\Application\Queries\InvokeDelegatedToolQuery;
use FlexCrm\Modules\McpHub\Application\Queries\ListMcpDomainsInput;
use FlexCrm\Modules\McpHub\Application\Queries\ListMcpDomainsQuery;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeMcp.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/modules/ai/McpHub/src/Contracts/CanonicalJson.php',
    '/modules/ai/McpHub/src/Contracts/McpFailure.php',
    '/modules/ai/McpHub/src/Contracts/ToolRiskClass.php',
    '/modules/ai/McpHub/src/Contracts/ToolDescriptor.php',
    '/modules/ai/McpHub/src/Domain/Context/FlexMcpScopeContext.php',
    '/modules/ai/McpHub/src/Infrastructure/StrictJsonLexicalGuard.php',
    '/modules/ai/McpHub/src/Infrastructure/RecursiveBoundarySchemaValidator.php',
    '/modules/ai/McpHub/src/Application/Services/ToolSchemaValidator.php',
    '/modules/ai/McpHub/src/Application/Services/CanonicalToolRegistry.php',
    '/modules/ai/McpHub/src/Application/Services/DynamicToolsetCatalog.php',
    '/modules/ai/McpHub/src/Application/Services/WireOperationMcpExecutor.php',
    '/modules/ai/McpHub/src/Application/Queries/DiscoverToolsQuery.php',
    '/modules/ai/McpHub/src/Application/Queries/DescribeToolQuery.php',
    '/modules/ai/McpHub/src/Application/Queries/InvokeDelegatedToolQuery.php',
    '/modules/ai/McpHub/src/Application/Queries/ListMcpDomainsQuery.php',
    '/modules/ai/McpHub/src/Application/Queries/GetConfirmationStatusQuery.php',
] as $relPath) {
    if (is_file($repoRoot.$relPath)) {
        require_once $repoRoot.$relPath;
    }
}

final class FlexMcpScopeContextAndNarrowingTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function wildcardCapabilitiesProvider(): iterable
    {
        yield 'global star' => ['*'];
        yield 'ai wildcard' => ['ai.*'];
        yield 'sales wildcard' => ['sales.*'];
        yield 'aifina wildcard' => ['aifina.*'];
        yield 'middle wildcard' => ['crm.*.view'];
    }

    #[Test]
    #[DataProvider('wildcardCapabilitiesProvider')]
    public function rejectsWildcardCapabilitiesInFlexMcpScopeContext(string $wildcardCap): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage("S11 Violation: wildcard capability [{$wildcardCap}] is strictly forbidden.");

        $this->makeScope(capabilities: ['ai.mcp.discover', $wildcardCap]);
    }

    #[Test]
    public function computesCanonicalBlake2b256HostScopeHashIndependentlyOfSeatOrder(): void
    {
        $hashA = FlexMcpScopeContext::computeHostScopeHash(
            accountId: '01950000-0000-7000-8000-000000000001',
            companyId: '01950000-0000-7000-8000-000000000002',
            actorId: '01950000-0000-7000-8000-000000000003',
            activeRoleId: '01950000-0000-7000-8000-000000000004',
            userAppSeats: ['app:construction', 'app:accounting', 'app:construction'],
            tariffSnapshotId: 'snap_v2_001',
            policyEpoch: 4,
            roleEpoch: 2,
            appSeatEpoch: 7,
        );

        $hashB = FlexMcpScopeContext::computeHostScopeHash(
            accountId: '01950000-0000-7000-8000-000000000001',
            companyId: '01950000-0000-7000-8000-000000000002',
            actorId: '01950000-0000-7000-8000-000000000003',
            activeRoleId: '01950000-0000-7000-8000-000000000004',
            userAppSeats: ['app:accounting', 'app:construction'],
            tariffSnapshotId: 'snap_v2_001',
            policyEpoch: 4,
            roleEpoch: 2,
            appSeatEpoch: 7,
        );

        $hashAfterPolicyBump = FlexMcpScopeContext::computeHostScopeHash(
            accountId: '01950000-0000-7000-8000-000000000001',
            companyId: '01950000-0000-7000-8000-000000000002',
            actorId: '01950000-0000-7000-8000-000000000003',
            activeRoleId: '01950000-0000-7000-8000-000000000004',
            userAppSeats: ['app:accounting', 'app:construction'],
            tariffSnapshotId: 'snap_v2_001',
            policyEpoch: 5,
            roleEpoch: 2,
            appSeatEpoch: 7,
        );

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $hashA);
        self::assertSame($hashA, $hashB);
        self::assertNotSame($hashA, $hashAfterPolicyBump);
    }

    #[Test]
    public function enforcesFiveDimensionalNarrowingAndBlocksOwnerRoleWithoutPersonalAppSeat(): void
    {
        $registry = $this->makeRegistryWithExtraTools(110);
        $catalog = new DynamicToolsetCatalog($registry);

        // Privileged top-level role with full tariff slot & capabilities, but WITHOUT personal AppSeat `app:accounting`
        $scopeWithoutSeat = $this->makeScope(
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled', 'aifina.core.enabled', 'aifina.upd.enabled', 'sales.core.enabled'],
            seats: [],
            capabilities: [
                'ai.mcp.discover',
                'knowledge.chunk.view',
                'office_ai.session.use',
                'treasury.calendar.read',
                'aifina.ledger.view',
                'aifina.payment.create',
                'sales.item.view',
                'sales.item.edit',
            ],
        );

        $narrowed = $catalog->narrowTools($scopeWithoutSeat);
        self::assertArrayNotHasKey('aifina_federation_get_deal_settlement_status', $narrowed);
        self::assertArrayHasKey('sales_extra_tool_001', $narrowed);

        try {
            (void) $catalog->authorizeToolCall($scopeWithoutSeat, 'aifina_federation_get_deal_settlement_status');
            self::fail('Expected 403 access.app_seat_required when personal AppSeat is missing.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.app_seat_required', $problem->errorCode);
        }

        // Suspended readonly tariff (D1) excludes mutating tools while keeping read tools
        $readonlyScope = $this->makeScope(
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled', 'aifina.core.enabled', 'sales.core.enabled'],
            seats: ['app:accounting'],
            capabilities: [
                'ai.mcp.discover',
                'knowledge.chunk.view',
                'office_ai.session.use',
                'treasury.calendar.read',
                'aifina.ledger.view',
                'aifina.payment.create',
                'sales.item.view',
                'sales.item.edit',
            ],
            tariffStatus: 'suspended_readonly',
        );

        $readonlyNarrowed = $catalog->narrowTools($readonlyScope);
        self::assertArrayHasKey('aifina_federation_get_deal_settlement_status', $readonlyNarrowed);
        self::assertArrayNotHasKey('aifina_create_payment_draft', $readonlyNarrowed);
        self::assertArrayNotHasKey('sales_mutate_tool', $readonlyNarrowed);

        // Agent allowlist (D4) restricts narrowed tools to allowlist intersection
        $allowlistedScope = $this->makeScope(
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'aifina.core.enabled', 'sales.core.enabled'],
            seats: ['app:accounting'],
            capabilities: ['ai.mcp.discover', 'treasury.calendar.read', 'aifina.ledger.view', 'sales.item.view'],
            allowlist: ['mcp_discover_tools', 'aifina_federation_get_deal_settlement_status'],
        );
        self::assertSame(
            ['aifina_federation_get_deal_settlement_status', 'mcp_discover_tools'],
            array_keys($catalog->narrowTools($allowlistedScope)),
        );
    }

    #[Test]
    public function servesPinnedToolsDefaultFullCursorPaginationAndProviderAdaptiveProfiles(): void
    {
        $registry = $this->makeRegistryWithExtraTools(110);
        $catalog = new DynamicToolsetCatalog($registry);

        $scope = $this->makeScope(
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'ai.rag.enabled', 'office_ai.core.enabled', 'aifina.core.enabled', 'aifina.upd.enabled', 'sales.core.enabled'],
            seats: ['app:accounting'],
            capabilities: [
                'ai.mcp.discover',
                'knowledge.chunk.view',
                'office_ai.session.use',
                'treasury.calendar.read',
                'aifina.ledger.view',
                'aifina.reconciliation.view',
                'aifina.bank.view',
                'aifina.tax.view',
                'aifina.payment.create',
                'aifina.document.post',
                'aifina.upd.issue',
                'sales.item.view',
                'sales.item.edit',
            ],
        );

        // 1. Default tools/list returns strictly 8 Pinned Meta-Tools + domainSummary
        $defaultListing = $catalog->listToolsForTransport($scope, 'pinned');
        self::assertCount(8, $defaultListing['tools']);
        self::assertSame(
            DynamicToolsetCatalog::PINNED_META_TOOLS,
            array_column($defaultListing['tools'], 'name'),
        );
        self::assertNotEmpty($defaultListing['domainSummary']);

        // 2. Full catalog mode paginates deterministically by 50 with ksort
        $page1 = $catalog->listToolsForTransport($scope, 'full');
        self::assertCount(50, $page1['tools']);
        self::assertIsString($page1['nextCursor']);

        $page2 = $catalog->listToolsForTransport($scope, 'full', $page1['nextCursor']);
        self::assertCount(50, $page2['tools']);
        self::assertIsString($page2['nextCursor']);

        $page3 = $catalog->listToolsForTransport($scope, 'full', $page2['nextCursor']);
        self::assertCount(27, $page3['tools']); // 8 pinned + 8 aifina + 110 read + 1 mutate = 127 total -> 50 + 50 + 27
        self::assertNull($page3['nextCursor']);

        $allNames = array_merge(
            array_column($page1['tools'], 'name'),
            array_column($page2['tools'], 'name'),
            array_column($page3['tools'], 'name'),
        );
        $sortedNames = $allNames;
        sort($sortedNames, SORT_STRING);
        self::assertSame($sortedNames, $allNames);

        // 3. Anthropic profile: 8 pinned with defer_loading=false, cache_control ephemeral on 8th (`office_protocol`), rest defer_loading=true
        $anthropicTools = $catalog->compileAnthropicToolsProfile($scope);
        self::assertCount(127, $anthropicTools);
        for ($i = 0; $i < 8; ++$i) {
            self::assertFalse($anthropicTools[$i]['defer_loading']);
        }
        self::assertSame('office_protocol', $anthropicTools[7]['name']);
        self::assertSame(['type' => 'ephemeral'], $anthropicTools[7]['cache_control']);
        for ($i = 8; $i < count($anthropicTools); ++$i) {
            self::assertTrue($anthropicTools[$i]['defer_loading']);
            self::assertArrayNotHasKey('cache_control', $anthropicTools[$i]);
        }

        $anthropicRefs = $catalog->discoverTools($scope, 'settlement', 'aifina', 5, 'anthropic');
        self::assertSame(
            [['type' => 'tool_reference', 'tool_name' => 'aifina_federation_get_deal_settlement_status']],
            array_slice($anthropicRefs, 0, 1),
        );

        // 4. OpenAI / Gemini / Grok profile: frozen 8 pinned tools + developer domain index + tail message hydration
        $openAiTurn1 = $catalog->compileFrozenPinnedProviderProfile($scope, 'openai', [
            ['role' => 'user', 'content' => 'Check deal settlement status'],
        ]);
        $openAiTurn2 = $catalog->compileFrozenPinnedProviderProfile(
            $scope,
            'openai',
            $openAiTurn1['messages'],
            ['aifina_federation_get_deal_settlement_status'],
        );

        self::assertCount(8, $openAiTurn1['tools']);
        self::assertSame($openAiTurn1['tools'], $openAiTurn2['tools']);
        self::assertSame($openAiTurn1['developer_block'], $openAiTurn2['developer_block']);
        self::assertCount(2, $openAiTurn2['messages']);
        self::assertStringContainsString('<discovered_tool_schemas>', (string) $openAiTurn2['messages'][1]['content']);
        self::assertSame(
            $openAiTurn1['cache_envelope']['expected_prefix_hash'],
            $openAiTurn2['cache_envelope']['expected_prefix_hash'],
        );
    }

    #[Test]
    public function blocksStaleHostScopeHashOnRedisEpochIncrementAndEmitsListChangedAndScopeDelta(): void
    {
        $liveEpochs = ['pol' => 3, 'rev' => 1, 'rol' => 2, 'seat' => 5];
        $emittedNotifications = [];

        $registry = $this->makeRegistryWithExtraTools(2);
        $catalog = new DynamicToolsetCatalog(
            registry: $registry,
            liveAuthzEpochReader: static function () use (&$liveEpochs): array {
                return $liveEpochs;
            },
            mcpNotificationSink: static function (array $notification) use (&$emittedNotifications): void {
                $emittedNotifications[] = $notification;
            },
        );

        $scope = $this->makeScope(
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'aifina.core.enabled', 'sales.core.enabled'],
            seats: ['app:accounting'],
            capabilities: ['ai.mcp.discover', 'aifina.ledger.view', 'sales.item.view'],
            policyEpoch: 3,
            roleEpoch: 2,
            appSeatEpoch: 5,
        );

        // Initially fresh
        $catalog->assertLiveScopeFresh($scope);
        self::assertCount(0, $emittedNotifications);

        // Increment app_seat_epoch in Redis between turns
        $liveEpochs['seat'] = 6;

        $reconciled = $catalog->reconcileMessagesWithLiveScope($scope, [
            ['role' => 'user', 'content' => 'Continue run'],
        ]);
        self::assertFalse($reconciled['fresh']);
        self::assertSame('notifications/tools/list_changed', $reconciled['mcp_notification']['method'] ?? null);
        self::assertStringContainsString('<scope_delta>', (string) $reconciled['scope_delta']);
        self::assertStringContainsString('app_seat_epoch:5->6', (string) $reconciled['messages'][1]['content']);

        $executor = new WireOperationMcpExecutor($catalog);
        try {
            (void) $executor->execute(
                scope: $scope,
                toolName: 'mcp_list_domains',
                rawArguments: [],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected stale host_scope_hash call to be blocked immediately.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('mcp.scope_epoch_stale', $problem->errorCode);
            self::assertSame('notifications/tools/list_changed', $problem->context['mcp_notification'] ?? null);
        }

        self::assertGreaterThanOrEqual(2, count($emittedNotifications));
    }

    #[Test]
    public function refusesToolDispatchWhenLiveAuthzEpochProofIsMissing(): void
    {
        $catalog = new DynamicToolsetCatalog(
            registry: $this->makeRegistryWithExtraTools(0),
            liveAuthzEpochReader: static fn (): array => [],
        );
        $executor = new WireOperationMcpExecutor($catalog);

        try {
            (void) $executor->execute(
                scope: $this->makeScope(),
                toolName: 'mcp_list_domains',
                rawArguments: [],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected a missing live authz epoch proof to fail closed before tool dispatch.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('mcp.scope_epoch_stale', $problem->errorCode);
            self::assertSame('pol', $problem->context['missing_epoch'] ?? null);
        }
    }

    #[Test]
    public function executesFivePinnedMetaQueryClassesEndToEnd(): void
    {
        $registry = $this->makeRegistryWithExtraTools(3);
        $catalog = new DynamicToolsetCatalog($registry);

        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            wireCellInvoker: static fn (string $cell, string $opId, array $args): array => [
                'executed_cell' => $cell,
                'operation_id' => $opId,
                'item_code' => $args['item_code'] ?? 'none',
            ],
            confirmationGateReader: static fn (FlexMcpScopeContext $s, string $gateId): ?array => $gateId === 'gate_001'
                ? ['gate_id' => 'gate_001', 'status' => 'approved', 'remaining_ttl_seconds' => 180, 'tool_name' => 'aifina_create_payment_draft']
                : null,
        );

        $scope = $this->makeScope(
            slots: ['plan:base'],
            features: ['ai.mcp.enabled', 'sales.core.enabled'],
            seats: [],
            capabilities: ['ai.mcp.discover', 'sales.item.view'],
        );

        $discoverOut = (new DiscoverToolsQuery($catalog))->executeWithScope(
            new DiscoverToolsInput(query: 'sales_extra', domain: 'sales', limit: 5),
            $scope,
        );
        self::assertSame('mcp.discover_tools', $discoverOut->logicalTool);
        self::assertCount(3, $discoverOut->tools);

        $describeOut = (new DescribeToolQuery($catalog))->executeWithScope(
            new DescribeToolInput(toolName: 'sales_extra_tool_001'),
            $scope,
        );
        self::assertSame('sales_extra_tool_001', $describeOut->toolName);
        self::assertStringStartsWith('jcs-sha256-v1:', $describeOut->contractHash);

        $domainsOut = (new ListMcpDomainsQuery($catalog))->executeWithScope(
            new ListMcpDomainsInput(),
            $scope,
        );
        self::assertSame('mcp.list_domains', $domainsOut->logicalTool);
        self::assertNotEmpty($domainsOut->domains);

        $gateStatusOut = (new GetConfirmationStatusQuery(
            gateReader: static fn (FlexMcpScopeContext $s, string $gateId): ?array => [
                'gate_id' => $gateId,
                'status' => 'pending',
                'remaining_ttl_seconds' => 240,
                'tool_name' => 'aifina_create_payment_draft',
            ],
        ))->executeWithScope(new GetConfirmationStatusInput('gate_abc'), $scope);
        self::assertSame('pending', $gateStatusOut->status);
        self::assertSame(240, $gateStatusOut->remainingTtlSeconds);

        $invokeOut = (new InvokeDelegatedToolQuery($executor))->executeWithScope(
            new InvokeDelegatedToolInput(toolName: 'sales_extra_tool_001', argumentsJson: '{"item_code":"SKU-10"}'),
            $scope,
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame('complete', $invokeOut->resultType);
        self::assertStringContainsString('"SKU-10"', $invokeOut->structuredContentJson);

        // S02: mcp_invoke_tool via executor rejects duplicate JSON keys in arguments_json with 400
        try {
            (void) $executor->execute(
                scope: $scope,
                toolName: 'mcp_invoke_tool',
                rawArguments: [
                    'tool_name' => 'sales_extra_tool_001',
                    'arguments_json' => '{"item_code":"A","item_code":"B"}',
                ],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected duplicate keys in mcp_invoke_tool arguments_json to be rejected with 400.');
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('mcp.duplicate_json_key', $problem->errorCode);
        }

        // Fail-closed handler execution when scopeResolver is missing or monotonic deadline < 201ms
        $ctx = new OperationContext(
            accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
            companyMode: 'multi_company',
            visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000010'),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 1_000_000_000,
            channel: 'mcp',
        );

        try {
            (void) (new DiscoverToolsQuery($catalog))->execute(new DiscoverToolsInput(query: 'sales'), $ctx);
            self::fail('Expected DiscoverToolsQuery without scopeResolver to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(401, $problem->httpStatus());
            self::assertSame('mcp.scope_context_required', $problem->errorCode);
        }

        try {
            (void) (new InvokeDelegatedToolQuery(
                executor: $executor,
                scopeResolver: static fn (): FlexMcpScopeContext => $scope,
                monotonicClock: static fn (): int => 900_000_000, // 100ms remaining (< 201ms)
            ))->execute(new InvokeDelegatedToolInput('sales_extra_tool_001', '{"item_code":"SKU-10"}'), $ctx);
            self::fail('Expected InvokeDelegatedToolQuery with < 201ms budget to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('wire.deadline_exceeded', $problem->errorCode);
        }
    }

    /**
     * @param list<string> $slots
     * @param list<string> $features
     * @param list<string> $seats
     * @param list<string> $capabilities
     * @param ?list<string> $allowlist
     */
    private function makeScope(
        array $slots = ['plan:base'],
        array $features = ['ai.mcp.enabled'],
        array $seats = [],
        array $capabilities = ['ai.mcp.discover'],
        ?array $allowlist = null,
        int $policyEpoch = 1,
        int $roleEpoch = 1,
        int $appSeatEpoch = 1,
        string $tariffStatus = 'active',
    ): FlexMcpScopeContext {
        $accountId = '01950000-0000-7000-8000-000000000001';
        $companyId = '01950000-0000-7000-8000-000000000002';
        $actorId = '01950000-0000-7000-8000-000000000003';
        $roleId = '01950000-0000-7000-8000-000000000004';
        $snapshotId = 'snap_v2_test';

        $hash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            userAppSeats: $seats,
            tariffSnapshotId: $snapshotId,
            policyEpoch: $policyEpoch,
            roleEpoch: $roleEpoch,
            appSeatEpoch: $appSeatEpoch,
        );

        return new FlexMcpScopeContext(
            accountId: $accountId,
            tenantDbName: 'acc_0195000000007000',
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            accountTariffSlots: $slots,
            accountTariffFeatures: $features,
            userAppSeats: $seats,
            activeRoleCapabilities: $capabilities,
            agentAllowlist: $allowlist,
            revocationEpoch: 1,
            policyEpoch: $policyEpoch,
            roleEpoch: $roleEpoch,
            appSeatEpoch: $appSeatEpoch,
            tariffSnapshotId: $snapshotId,
            hostScopeHash: $hash,
            authTransport: 'ed25519_assertion',
            accountTariffStatus: $tariffStatus,
        );
    }

    private function makeRegistryWithExtraTools(int $extraReadCount): CanonicalToolRegistry
    {
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };

        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $registry->registerCanonicalAiAndAifinaTools();

        for ($i = 1; $i <= $extraReadCount; ++$i) {
            $suffix = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $registry->registerArrayDescriptor([
                'schema_version' => 2,
                'name' => 'sales_extra_tool_'.$suffix,
                'x-flexcrm-logical-tool' => 'sales.extra_tool_'.$suffix,
                'operation_id' => 'sales.items.read_'.$suffix,
                'handler_fqcn' => 'FlexCrm\\Modules\\Sales\\Application\\Queries\\GetSalesEntityCardQuery',
                'module' => 'sales',
                'owner_cell' => 'crm',
                'description' => 'Read authorized sales catalog item details for progressive discovery test.',
                'pinned' => false,
                'deferred' => true,
                'cache_scope' => 'principal',
                'risk_mode' => 'read',
                'required_tariff_slot' => 'plan:base',
                'required_tariff_feature' => 'sales.core.enabled',
                'required_app_seat' => null,
                'required_permissions' => ['sales.item.view'],
                'input_schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'item_code' => ['type' => 'string'],
                    ],
                ],
            ]);
        }

        $registry->registerArrayDescriptor([
            'schema_version' => 2,
            'name' => 'sales_mutate_tool',
            'x-flexcrm-logical-tool' => 'sales.mutate_tool',
            'operation_id' => 'sales.items.mutate',
            'handler_fqcn' => 'FlexCrm\\Modules\\Sales\\Application\\Actions\\UpdateDealAction',
            'module' => 'sales',
            'owner_cell' => 'crm',
            'description' => 'Mutate sales item under automatic reversible risk class.',
            'pinned' => false,
            'deferred' => true,
            'cache_scope' => 'principal',
            'risk_mode' => 'mutate_auto',
            'required_tariff_slot' => 'plan:base',
            'required_tariff_feature' => 'sales.core.enabled',
            'required_app_seat' => null,
            'required_permissions' => ['sales.item.edit'],
            'input_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'item_code' => ['type' => 'string'],
                ],
            ],
        ]);

        return $registry;
    }
}
