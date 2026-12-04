<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Ai\Feature;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Modules\AgentRuntime\Application\Services\StrictHitlGateAuthorizer;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ActionJournal;
use FlexCrm\Modules\McpHub\Application\Queries\DescribeToolInput;
use FlexCrm\Modules\McpHub\Application\Queries\DescribeToolQuery;
use FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsInput;
use FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsQuery;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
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

        $proxyInvocations = 0;
        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyInvocations): array {
                ++$proxyInvocations;

                return ['structuredContent' => ['balance_minor' => 125_000]];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:e105_aifina',
            liveAifinaSchemaProvider: static function (string $toolName) use ($registry): ?array {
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
        );

        // company_owner has account slots app:accounting + app:construction & capabilities, but NO personal AppSeat
        $ownerWithoutSeat = $this->makeScope(
            actorId: self::REQUESTER_ID,
            slots: ['plan:base', 'app:accounting', 'app:construction'],
            features: ['ai.mcp.enabled', 'aifina.core.enabled', 'construction.core.enabled'],
            seats: [],
            capabilities: ['ai.mcp.discover', 'aifina.ledger.view', 'construction.site.view'],
        );

        // D2: 403 access.app_seat_required on aifina_* AND construction_*
        foreach ([
            ['aifina_get_counterparty_balance', ['counterparty_ref' => 'cp-1']],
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

        // Grant personal AppSeat app:accounting -> aifina_get_counterparty_balance succeeds via Proxyma + schema_sha256 check
        $ownerWithSeat = $this->makeScope(
            actorId: self::REQUESTER_ID,
            slots: ['plan:base', 'app:accounting'],
            features: ['ai.mcp.enabled', 'aifina.core.enabled'],
            seats: ['app:accounting'],
            capabilities: ['ai.mcp.discover', 'aifina.ledger.view'],
        );
        $aifinaResult = $executor->execute(
            $ownerWithSeat,
            'aifina_get_counterparty_balance',
            ['counterparty_ref' => 'cp-1'],
            10_000_000_000,
            1_000_000_000,
        );
        self::assertSame(1, $proxyInvocations);
        self::assertSame(125_000, $aifinaResult['structuredContent']['balance_minor']);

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

        // Verify all 5 AI modules are composed in apps/ai/bootstrap/providers.php
        $providersSource = (string) file_get_contents(dirname(__DIR__, 4).'/apps/ai/bootstrap/providers.php');
        foreach ([
            'ExternalEgressServiceProvider',
            'AgentRuntimeServiceProvider',
            'McpHubServiceProvider',
            'KnowledgeRagServiceProvider',
            'OfficeAiBridgeServiceProvider',
        ] as $providerClass) {
            self::assertStringContainsString($providerClass, $providersSource);
        }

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
