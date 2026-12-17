<?php

declare(strict_types=1);

namespace FlexCrm\Apps\Central\Tests\Contract;

use Closure;
use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\Access\Application\Actions\CreateRoleAction;
use FlexCrm\Modules\Access\Application\Queries\EvaluateAccessBatchQuery;
use FlexCrm\Modules\Access\Infrastructure\AccessModuleManifest;
use FlexCrm\Modules\AiMetering\AiMeteringModuleManifest;
use FlexCrm\Modules\Billing\Application\Actions\AmendmentQuoteItemSpec;
use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftAction;
use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftInput;
use FlexCrm\Modules\Billing\Application\Queries\CalculateQuoteInput;
use FlexCrm\Modules\Billing\Application\Queries\CalculateQuoteQuery;
use FlexCrm\Modules\Billing\Application\Queries\QuoteItemSpec;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\PublishedTariffQuotes;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use FlexCrm\Modules\Billing\BillingModuleManifest;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Modules\Billing\Domain\Contracts\PricingQuoteRepository;
use FlexCrm\Modules\Entitlements\Application\Actions\AssignAppSeatAction;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Contract test suite for E6.6 (`CF-09`, `CF-10`, `ADR-N03`, `ADR-N04`, `ADR-N22`, `S02`, `S13`):
 * - Positive: all 25 canonical MCP tools (`access_*` x14, `tariffs_*` x8, `billing_*` x3),
 *   strict naming `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (0 dots), permission catalog bijection,
 *   11 critical HITL ConfirmationGate mutations (`at1:` JCS hash), and canonical Wire RPC budgets/headers.
 * - Negative 1: Wire low deadline (`< 151ms`) / invalid signature returns HMAC-signed 4xx/5xx `DomainProblem`.
 * - Negative 2: HITL bypass attempt without valid `at1:` ticket returns `409 confirmation.required`.
 * - Negative 3: `billing_create_amendment_draft` strictly enforces No Auto-Charge (`status=draft`, `checkout_url`, 0 gateway charges).
 */
final class AccessTariffBillingMcpAndWireContractTest extends TestCase
{
    private const string MCP_NAME_PATTERN = '/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/';

    /** @var list<string> */
    private const array EXPECTED_MCP_TOOLS = [
        'access_assign_role',
        'access_create_role',
        'access_explain_decision',
        'access_get_active_context',
        'access_get_fls_mask',
        'access_get_role_permissions',
        'access_grant_entity_share',
        'access_list_permission_catalog',
        'access_list_roles',
        'access_list_user_assignments',
        'access_revoke_entity_share',
        'access_revoke_role',
        'access_switch_active_role',
        'access_update_role',
        'billing_create_amendment_draft',
        'billing_get_account_balance',
        'billing_list_invoices',
        'tariffs_assign_app_seat',
        'tariffs_calculate_quote',
        'tariffs_get_catalog',
        'tariffs_get_subscription_usage',
        'tariffs_list_app_seat_assignments',
        'tariffs_resolve_over_quota_seats',
        'tariffs_revoke_app_seat',
        'tariffs_transfer_app_seat',
    ];

    /** @var list<string> */
    private const array EXPECTED_HITL_TOOLS = [
        'access_assign_role',
        'access_create_role',
        'access_grant_entity_share',
        'access_revoke_entity_share',
        'access_revoke_role',
        'access_update_role',
        'billing_create_amendment_draft',
        'tariffs_assign_app_seat',
        'tariffs_resolve_over_quota_seats',
        'tariffs_revoke_app_seat',
        'tariffs_transfer_app_seat',
    ];

    /** @var list<string> */
    private const array EXPECTED_WIRE_PATHS = [
        '/internal/v1/central/ai-metering/release',
        '/internal/v1/central/ai-metering/reserve',
        '/internal/v1/central/ai-metering/settle',
        '/internal/v1/central/entitlements/snapshot',
        '/internal/v1/central/seats/assign',
        '/internal/v1/central/seats/assign-base',
        '/internal/v1/central/seats/confirm-lease',
        '/internal/v1/central/seats/release-all',
        '/internal/v1/central/seats/release-base',
        '/internal/v1/central/seats/revoke',
        '/internal/v1/central/seats/transfer',
        '/internal/v1/crm/access/evaluate-batch',
        '/internal/v1/crm/access/release-app-seat',
    ];

    private ClassLoader $accessLoader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accessLoader = new ClassLoader();
        $this->accessLoader->addPsr4('FlexCrm\\Modules\\Access\\', dirname(__DIR__, 4).'/modules/crm/Access/src');
        $this->accessLoader->register();
    }

    protected function tearDown(): void
    {
        $this->accessLoader->unregister();
        parent::tearDown();
    }

    public function test_positive_all_mcp_tools_wire_routes_hitl_policies_and_catalog_bijection(): void
    {
        $repoRoot = dirname(__DIR__, 4);

        $crmJsonPath = $repoRoot.'/contracts/crm/operations.json';
        $centralJsonPath = $repoRoot.'/contracts/central/operations.json';
        $catalogJsonPath = $repoRoot.'/architecture/manifests/access-catalog.json';

        self::assertFileExists($crmJsonPath);
        self::assertFileExists($centralJsonPath);
        self::assertFileExists($catalogJsonPath);

        /** @var array<string, mixed> $crmContract */
        $crmContract = json_decode((string) file_get_contents($crmJsonPath), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $centralContract */
        $centralContract = json_decode((string) file_get_contents($centralJsonPath), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $catalog */
        $catalog = json_decode((string) file_get_contents($catalogJsonPath), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('FlexCrm-', $crmContract['header_prefix']);
        self::assertSame('FlexCrm-', $centralContract['header_prefix']);

        // Re-compile live via SdkManifestBridge + ManifestCompiler to prove byte-determinism against checked-in contracts
        $bridge = new SdkManifestBridge();
        $compiler = new ManifestCompiler();

        $crmCompiled = $compiler->compile(
            $bridge->bridgeManifests([new AccessModuleManifest()], 'crm'),
            $bridge->makeCompilerConfig('crm', '/tmp/e66-test-crm', '/tmp/e66-test-crm/manifest.php'),
        );
        $centralCompiled = $compiler->compile(
            $bridge->bridgeManifests([
                new EntitlementsModuleManifest(),
                new BillingModuleManifest(),
                new AiMeteringModuleManifest(),
            ], 'central'),
            $bridge->makeCompilerConfig('central', '/tmp/e66-test-central', '/tmp/e66-test-central/manifest.php'),
        );

        self::assertSame($crmContract['manifest_hash'], $crmCompiled->manifestJcsHash);
        self::assertSame($centralContract['manifest_hash'], $centralCompiled->manifestJcsHash);
        self::assertSame(14, $crmCompiled->mcpToolsCount);
        self::assertSame(11, $centralCompiled->mcpToolsCount);

        /** @var array<string, array<string, mixed>> $allOps */
        $allOps = array_merge($crmContract['operations'], $centralContract['operations']);
        /** @var array<string, mixed> $catalogPermissions */
        $catalogPermissions = $catalog['permissions'];

        $foundMcpTools = [];
        $foundHitlTools = [];
        $foundWirePaths = [];

        foreach ($allOps as $opId => $op) {
            /** @var list<array{permissionKey: string}> $perms */
            $perms = $op['permissions'];
            self::assertNotEmpty($perms, sprintf('Operation "%s" must declare #[RequiresPermission].', $opId));
            foreach ($perms as $perm) {
                $key = $perm['permissionKey'];
                self::assertArrayHasKey(
                    $key,
                    $catalogPermissions,
                    sprintf('Permission "%s" on operation "%s" is missing from architecture/manifests/access-catalog.json.', $key, $opId),
                );
            }

            if (is_array($op['mcp'])) {
                $toolName = (string) $op['mcp']['name'];
                self::assertStringNotContainsString('.', $toolName, sprintf('CF-09 violation: dot in MCP tool "%s".', $toolName));
                self::assertMatchesRegularExpression(self::MCP_NAME_PATTERN, $toolName);
                $foundMcpTools[] = $toolName;

                if ($op['hitl_policy'] === 'required_confirmation_gate') {
                    $foundHitlTools[] = $toolName;
                    self::assertTrue((bool) $op['mutation']);
                    self::assertSame('required_jcs_24h', $op['idempotency_policy']);
                    self::assertFalse((bool) $op['mcp']['readOnlyHint']);
                }
            }

            if (is_array($op['wire'])) {
                $wirePath = (string) $op['wire']['path'];
                $foundWirePaths[] = $wirePath;
                self::assertGreaterThanOrEqual(201, (int) $op['wire']['minCallerBudgetMs']);
                self::assertGreaterThanOrEqual(151, (int) $op['wire']['minReceiverBudgetMs']);
                self::assertNotContains('comms', $op['wire']['allowedCallers']);
            }
        }

        sort($foundMcpTools, SORT_STRING);
        sort($foundHitlTools, SORT_STRING);
        sort($foundWirePaths, SORT_STRING);

        self::assertSame(self::EXPECTED_MCP_TOOLS, $foundMcpTools);
        self::assertSame(self::EXPECTED_HITL_TOOLS, $foundHitlTools);
        self::assertSame(self::EXPECTED_WIRE_PATHS, $foundWirePaths);
    }

    public function test_negative_1_low_deadline_or_invalid_wire_signature_returns_hmac_signed_4xx_5xx(): void
    {
        $bridge = new SdkManifestBridge();
        $batchSpec = $bridge->reflectOperationClass(EvaluateAccessBatchQuery::class);

        $keyRing = new class implements KeyRingInterface {
            private readonly WireKey $key;

            public function __construct()
            {
                $this->key = new WireKey('k-e66-test-1', str_repeat('a', 64));
            }

            public function signingKey(string $issuerCell): WireKey
            {
                return $this->key;
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === $this->key->id ? $this->key : null;
            }
        };

        $fixedUnixMs = 1_764_828_000_000;
        $nonceStore = new InMemoryRingNonceStore();
        $callerConfig = new WireHeaderConfig(
            prefix: 'FlexCrm',
            localCell: 'central',
            cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
        );
        $receiverConfig = new WireHeaderConfig(
            prefix: 'FlexCrm',
            localCell: 'crm',
            cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
        );
        $wireCaller = new WireProtocol($callerConfig, $keyRing, unixMs: static fn (): int => $fixedUnixMs, nonceStore: $nonceStore);
        $wireReceiver = new WireProtocol($receiverConfig, $keyRing, unixMs: static fn (): int => $fixedUnixMs, nonceStore: $nonceStore);
        $projector = new ProblemProjector();

        $accountId = KernelUuidV7::generate();
        $companyId = KernelUuidV7::generate();
        $actorId = KernelUuidV7::generate();
        $roleId = KernelUuidV7::generate();
        $operationId = KernelUuidV7::generate();
        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $traceparent = '00-'.$traceId.'-00f067aa0ba902b7-01';

        $wireContext = WireContext::fromClaims([
            'account_id' => $accountId,
            'incarnation' => 'acc_1',
            'scope_id' => $companyId,
            'scope_mode' => 'scoped',
            'actor_id' => $actorId,
            'active_role_id' => $roleId,
            'active_role_slug' => 'account_owner',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'central',
            'audience_cell' => 'crm',
            'issued_at_unix_ms' => $fixedUnixMs,
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $callerConfig);

        $wireOp = new WireOperation(
            name: 'access.evaluate_batch',
            method: 'POST',
            path: '/internal/v1/crm/access/evaluate-batch',
            mutation: false,
        );
        $requestJson = '{"checks":[{"permissionKey":"access.roles.view"}]}';

        // 1a. Low Wire deadline (< 151ms receiver floor) rejected by real WireProtocol::verifyRequest()
        $lowDeadlineRequest = $wireCaller->request(
            operation: $wireOp,
            context: $wireContext,
            operationId: $operationId,
            idempotencyKey: null,
            json: $requestJson,
            deadlineMs: 100,
            traceparent: $traceparent,
        );

        $wireDeadlineError = null;
        try {
            $wireReceiver->verifyRequest($lowDeadlineRequest, $wireOp);
            self::fail('Expected WireProtocol::verifyRequest() to reject 100ms < 151ms Wire budget.');
        } catch (WireError $e) {
            $wireDeadlineError = $e;
        }
        self::assertSame(504, $wireDeadlineError->status);
        self::assertSame('deadline_exceeded', $wireDeadlineError->errorCode);

        // Signed 504 rejection verified by caller via WireProtocol::verifyResponse()
        $wire504Response = $wireReceiver->rejectRequest($lowDeadlineRequest, $wireDeadlineError, 100);
        self::assertSame(504, $wire504Response->status);
        $wire504Receipt = $wireCaller->verifyResponse($lowDeadlineRequest, 'crm', $wire504Response);
        self::assertSame(504, $wire504Receipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $wire504Receipt->result->outcome);

        // 1b. Real OperationPipeline::execute() on OperationChannel::WIRE with 100ms budget -> 504 protocol.deadline_exceeded
        $nowNs = 10_000_000_000_000;
        $handlerCalls = 0;
        $db = $this->createPipelineFakeConnection();
        $pipeline = $this->createTestOperationPipeline(
            db: $db,
            nowNs: $nowNs,
            handlerCalls: $handlerCalls,
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            roleId: $roleId,
        );

        $deadlineProblem = null;
        try {
            $_ = $pipeline->execute(
                $batchSpec,
                new OperationRequestEnvelope(
                    channel: OperationChannel::WIRE,
                    rawJsonBody: $lowDeadlineRequest->body,
                    routeParams: [],
                    queryParams: [],
                    headers: $lowDeadlineRequest->headers,
                    traceId: $traceId,
                    deadlineMonotonicNs: $nowNs + (100 * 1_000_000),
                    callerCell: 'central',
                ),
            );
            self::fail('Expected OperationPipeline::execute() to throw DomainProblem(protocol.deadline_exceeded) on 100ms Wire budget.');
        } catch (DomainProblem $e) {
            $deadlineProblem = $e;
        }
        self::assertSame('protocol.deadline_exceeded', $deadlineProblem->errorCode);
        self::assertSame(504, $deadlineProblem->httpStatus());
        self::assertSame(0, $db->begins);
        self::assertSame(0, $handlerCalls);

        $signed504 = $projector->toSignedWireRejection($deadlineProblem, $wireReceiver, $lowDeadlineRequest, 'trace-e66-504');
        self::assertSame(504, $signed504['status']);
        self::assertArrayHasKey('FlexCrm-Signature', $signed504['headers']);
        self::assertArrayHasKey('FlexCrm-Content-Digest', $lowDeadlineRequest->headers);
        $receipt = $wireCaller->verifyResponse($lowDeadlineRequest, 'crm', new WireResponse($signed504['status'], $signed504['headers'], $signed504['body']));
        self::assertSame(504, $receipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        foreach (array_keys($signed504['headers']) as $headerName) {
            self::assertStringStartsNotWith('X-Flex', $headerName);
        }

        // 1c. Forged Wire signature rejected by real WireProtocol::verifyRequest() -> HMAC-signed 401
        $validSignedRequest = $wireCaller->request(
            operation: $wireOp,
            context: $wireContext,
            operationId: KernelUuidV7::generate(),
            idempotencyKey: null,
            json: $requestJson,
            deadlineMs: 500,
            traceparent: $traceparent,
        );
        $forgedHeaders = $validSignedRequest->headers;
        $forgedHeaders['FlexCrm-Signature'] = 'v1;kid=k-e66-test-1;sig='.str_repeat('0', 64);
        $forgedRequest = new WireRequest(
            method: $validSignedRequest->method,
            path: $validSignedRequest->path,
            headers: $forgedHeaders,
            body: $validSignedRequest->body,
        );

        $wireSigError = null;
        try {
            $wireReceiver->verifyRequest($forgedRequest, $wireOp);
            self::fail('Expected WireProtocol::verifyRequest() to reject forged HMAC signature with 401 invalid_signature.');
        } catch (WireError $e) {
            $wireSigError = $e;
        }
        self::assertSame(401, $wireSigError->status);
        self::assertSame('invalid_signature', $wireSigError->errorCode);

        $wire401Response = $wireReceiver->rejectRequest($forgedRequest, $wireSigError);
        self::assertSame(401, $wire401Response->status);
        self::assertArrayHasKey('FlexCrm-Signature', $wire401Response->headers);
        self::assertArrayHasKey('request_hash', json_decode($wire401Response->body, true, flags: JSON_THROW_ON_ERROR));

        $wire401Receipt = $wireCaller->verifyResponse($forgedRequest, 'crm', $wire401Response);
        self::assertSame(401, $wire401Receipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $wire401Receipt->result->outcome);

        $signed401 = $projector->toSignedWireRejection(
            new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'wire.'.$wireSigError->errorCode,
                detail: $wireSigError->getMessage(),
                httpStatusOverride: $wireSigError->status,
            ),
            $wireReceiver,
            $forgedRequest,
            'trace-e66-401',
        );
        self::assertSame(401, $signed401['status']);
        self::assertArrayHasKey('FlexCrm-Signature', $signed401['headers']);
        self::assertArrayHasKey('FlexCrm-Content-Digest', $forgedRequest->headers);
        $receipt = $wireCaller->verifyResponse($forgedRequest, 'crm', new WireResponse($signed401['status'], $signed401['headers'], $signed401['body']));
        self::assertSame(401, $receipt->result->status);
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
    }

    public function test_negative_2_hitl_confirmation_gate_blocks_bypass_and_accepts_valid_at1_jcs_ticket(): void
    {
        $bridge = new SdkManifestBridge();
        $jcs = new JcsCanonicalizer();
        $projector = new ProblemProjector();

        $criticalClasses = [
            'tariffs_assign_app_seat' => [
                'class' => AssignAppSeatAction::class,
                'payload' => [
                    'targetUserId' => KernelUuidV7::generate(),
                    'slotKey' => 'app:construction',
                ],
            ],
            'access_create_role' => [
                'class' => CreateRoleAction::class,
                'payload' => [
                    'slug' => 'estimator_lead',
                    'name' => 'Estimator Lead',
                    'permissionItems' => [
                        ['permissionKey' => 'sales.deal.view', 'dataScope' => 'company'],
                    ],
                ],
            ],
            'billing_create_amendment_draft' => [
                'class' => CreateAmendmentDraftAction::class,
                'payload' => [
                    'items' => [
                        ['slotKey' => 'app:construction', 'quantity' => 3, 'unitPriceMinor' => 120000],
                    ],
                    'billingCycle' => 'monthly',
                    'currency' => 'RUB',
                ],
            ],
        ];

        $nowNs = 10_000_000_000_000;
        $accountId = KernelUuidV7::generate();
        $companyId = KernelUuidV7::generate();
        $actorId = KernelUuidV7::generate();
        $roleId = KernelUuidV7::generate();

        foreach ($criticalClasses as $expectedTool => $cfg) {
            $spec = $bridge->reflectOperationClass($cfg['class']);
            self::assertSame(OperationPipeline::HITL_CONFIRMATION_GATE, $spec->hitlPolicy);
            self::assertNotNull($spec->mcp);
            self::assertSame($expectedTool, $spec->mcp['name']);

            $handlerCalls = 0;
            $db = $this->createPipelineFakeConnection();
            $pipeline = $this->createTestOperationPipeline(
                db: $db,
                nowNs: $nowNs,
                handlerCalls: $handlerCalls,
                accountId: $accountId,
                companyId: $companyId,
                actorId: $actorId,
                roleId: $roleId,
            );

            $rawBody = json_encode($cfg['payload'], JSON_THROW_ON_ERROR);
            $validTicket = 'at1:'.hash('sha256', $jcs->canonicalizeValue($cfg['payload'], zeroFloat: true));

            // Bypass attempt without ticket -> OperationPipeline ConfirmationGate@0 rejects with 409 confirmation.required before Tx1
            try {
                $_ = $pipeline->execute(
                    $spec,
                    new OperationRequestEnvelope(
                        channel: OperationChannel::MCP,
                        rawJsonBody: $rawBody,
                        routeParams: [],
                        queryParams: [],
                        headers: [],
                        traceId: 'trace-e66-hitl-missing',
                        deadlineMonotonicNs: $nowNs + 5_000_000_000,
                        idempotencyKey: 'idemp-missing-'.$expectedTool,
                        approvalTicket: null,
                    ),
                );
                self::fail(sprintf('Expected 409 confirmation.required for "%s" without ticket.', $expectedTool));
            } catch (DomainProblem $problem) {
                self::assertSame(409, $problem->httpStatus());
                self::assertSame('confirmation.required', $problem->errorCode);
                $mcpErr = $projector->toMcpError($problem, 'trace-e66-hitl-missing');
                self::assertTrue($mcpErr['isError']);
                self::assertSame(409, $mcpErr['structuredContent']['status']);
                self::assertSame('confirmation.required', $mcpErr['structuredContent']['error_code']);
            }
            self::assertSame(0, $db->begins, 'ConfirmationGate failure in Tx0 must never begin Tx1.');
            self::assertSame(0, $handlerCalls);

            // Tampered ticket -> OperationPipeline ConfirmationGate@0 rejects with 409 confirmation.required before Tx1
            try {
                $_ = $pipeline->execute(
                    $spec,
                    new OperationRequestEnvelope(
                        channel: OperationChannel::MCP,
                        rawJsonBody: $rawBody,
                        routeParams: [],
                        queryParams: [],
                        headers: [],
                        traceId: 'trace-e66-hitl-tampered',
                        deadlineMonotonicNs: $nowNs + 5_000_000_000,
                        idempotencyKey: 'idemp-tampered-'.$expectedTool,
                        approvalTicket: 'at1:'.str_repeat('0', 64),
                    ),
                );
                self::fail(sprintf('Expected 409 confirmation.required for "%s" with wrong hash.', $expectedTool));
            } catch (DomainProblem $problem) {
                self::assertSame(409, $problem->httpStatus());
                self::assertSame('confirmation.required', $problem->errorCode);
            }
            self::assertSame(0, $db->begins);
            self::assertSame(0, $handlerCalls);

            // Valid JCS-bound at1: ticket -> passes ConfirmationGate@0 inside OperationPipeline and commits Tx1
            $result = $pipeline->execute(
                $spec,
                new OperationRequestEnvelope(
                    channel: OperationChannel::MCP,
                    rawJsonBody: $rawBody,
                    routeParams: [],
                    queryParams: [],
                    headers: [],
                    traceId: 'trace-e66-hitl-valid',
                    deadlineMonotonicNs: $nowNs + 5_000_000_000,
                    idempotencyKey: 'idemp-valid-'.$expectedTool,
                    approvalTicket: $validTicket,
                ),
            );
            self::assertSame(200, $result->httpStatus);
            self::assertNotNull($result->mcpResult);
            self::assertFalse($result->mcpResult['isError']);
            self::assertSame(1, $db->begins);
            self::assertSame(1, $db->commits);
            self::assertSame(1, $handlerCalls);
        }
    }

    public function test_negative_3_billing_create_amendment_draft_strictly_no_auto_charge(): void
    {
        $lockedQuotes = [];
        $quoteRepo = new class($lockedQuotes) implements PricingQuoteRepository {
            /** @param array<string, array<string, mixed>> $store */
            public function __construct(public array &$store) {}
            public function lockQuote(array $quote): array
            {
                $this->store[(string) $quote['id']] = $quote;
                return $quote;
            }
            public function findById(string $accountId, string $quoteId): ?array
            {
                return $this->store[$quoteId] ?? null;
            }
            public function consumeAtomically(string $accountId, string $quoteId, string $expectedJcsHash, ?string $currentBaseRevisionId, DateTimeImmutable $now, ?string $consumedInvoiceId = null): ?array
            {
                return null;
            }
            public function voidQuote(string $accountId, string $quoteId): void {}
        };

        $settledCalls = 0;
        $createdInvoices = [];
        $invoiceRepo = new class($settledCalls, $createdInvoices) implements InvoiceRepository {
            /** @param list<array<string, mixed>> $created */
            public function __construct(public int &$settledCalls, public array &$created) {}
            public function createInvoice(array $invoice): array
            {
                $invoice['created_at'] = '2026-12-04T06:00:00Z';
                $this->created[] = $invoice;
                return $invoice;
            }
            public function findInvoice(string $accountId, string $invoiceId): ?array { return null; }
            public function markSettled(string $accountId, string $invoiceId, DateTimeImmutable $settledAt): array
            {
                ++$this->settledCalls;
                throw new \LogicException('No Auto-Charge invariant violated: markSettled must NEVER be called by CreateAmendmentDraftAction.');
            }
            public function voidUnpaidInvoice(string $accountId, string $invoiceId, DateTimeImmutable $voidedAt): bool { return false; }
            public function markOverdue(string $accountId, string $invoiceId, DateTimeImmutable $overdueAt): array { return []; }
        };

        $now = new DateTimeImmutable('2026-12-04T06:00:00Z', new DateTimeZone('UTC'));
        $calculator = new HamiltonTariffPriceCalculator(
            quotes: $quoteRepo,
            invoices: $invoiceRepo,
            clock: static fn (): DateTimeImmutable => $now,
        );

        $catalog = $this->createStub(CatalogRepository::class);
        $versionId = KernelUuidV7::generate();
        $catalog->method('findPublishedVersion')->willReturn(['id' => $versionId]);
        $catalog->method('findComponentsByVersion')->willReturn(['app:construction' => [
            'slot_key' => 'app:construction',
            'availability_status' => 'ga',
            'tax_category' => 'ru_registry_software_license',
            'revenue_recognition' => 'ratable_over_period',
            'editions' => [[
                'edition_code' => 'standard', 'billing_cycles' => ['monthly'], 'currency' => 'RUB',
                'tier_mode' => 'flat_unit', 'min_qty' => 1, 'max_qty' => null, 'unit_step' => 1, 'flat_fee_minor' => 0,
                'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 120000]],
            ]],
        ]]);
        $quotes = new PublishedTariffQuotes($calculator, $catalog);
        $query = new CalculateQuoteQuery($quotes);
        $action = new CreateAmendmentDraftAction($quotes, $invoiceRepo);
        $ctx = $this->makeContext(channel: 'mcp');

        $preview = $query->execute(new CalculateQuoteInput([new QuoteItemSpec('app:construction', 5, 120000)]), $ctx);
        self::assertSame(732000, $preview->totalGrossMinor);
        self::assertSame([], $lockedQuotes);

        $item = new AmendmentQuoteItemSpec('app:construction', 5, 120000);
        foreach ([
            [new CreateAmendmentDraftInput([new AmendmentQuoteItemSpec('app:construction', 5, 1)]), 'billing.catalog_item_mismatch'],
            [new CreateAmendmentDraftInput([$item, $item]), 'billing.catalog_item_mismatch'],
            [new CreateAmendmentDraftInput([$item], catalogVersionId: KernelUuidV7::generate()), 'billing.catalog_version_unavailable'],
            [new CreateAmendmentDraftInput([$item], softwareRegistryExempt: true), 'billing.unsupported_seller_terms'],
        ] as [$invalid, $reason]) {
            try {
                $_ = $action->execute($invalid, $ctx);
                self::fail('The draft must use the current published catalog and verified seller terms.');
            } catch (DomainProblem $error) {
                self::assertSame($reason, $error->errorCode);
            }
        }
        self::assertSame([], $lockedQuotes);
        self::assertSame([], $createdInvoices);

        $out = $action->execute(
            new CreateAmendmentDraftInput(
                items: [
                    new AmendmentQuoteItemSpec(
                        slotKey: 'app:construction',
                        quantity: 5,
                        unitPriceMinor: 120000,
                    ),
                ],
                billingCycle: 'monthly',
                currency: 'RUB',
                sellerTaxRegime: 'osno_vat_22',
            ),
            $ctx,
        );

        self::assertSame('draft', $out->status);
        self::assertFalse($out->autoCharged);
        self::assertSame(0, $settledCalls);
        self::assertCount(1, $createdInvoices);
        self::assertSame('draft', $createdInvoices[0]['status']);
        self::assertSame('test', $createdInvoices[0]['environment']);
        self::assertNull($createdInvoices[0]['settled_at']);
        self::assertStringContainsString('https://billing.flexcrm.local/checkout/', $out->checkoutUrl);
        self::assertStringContainsString($out->quoteJcsHash, $out->checkoutUrl);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $out->quoteJcsHash);
        self::assertSame($preview->totalGrossMinor, $out->totalGrossMinor);
        self::assertSame($versionId, $lockedQuotes[$out->quoteId]['catalog_version_id']);
        self::assertSame($out->totalNetMinor + $out->totalVatMinor, $out->totalGrossMinor);
    }

    private function makeContext(string $channel = 'rest', int $remainingMs = 5000): OperationContext
    {
        $company = UuidV7::fromString(KernelUuidV7::generate());

        return new OperationContext(
            accountId: UuidV7::fromString(KernelUuidV7::generate()),
            activeCompanyId: $company,
            companyMode: 'single',
            visibleCompanyIds: [$company->value],
            actorUserId: UuidV7::fromString(KernelUuidV7::generate()),
            activeRoleId: UuidV7::fromString(KernelUuidV7::generate()),
            orgScopeLtree: 'root.sales',
            licensedAppSlots: ['plan:base', 'app:construction'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: 'idemp-'.KernelUuidV7::generate(),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + ($remainingMs * 1_000_000),
            channel: $channel,
        );
    }

    private function createTestOperationPipeline(
        ConnectionInterface $db,
        int $nowNs,
        int &$handlerCalls,
        string $accountId,
        string $companyId,
        string $actorId,
        string $roleId,
    ): OperationPipeline {
        $jcs = new JcsCanonicalizer();
        $handler = new class($handlerCalls) {
            public function __construct(private int &$calls) {}

            /** @return array<string, mixed> */
            #[\NoDiscard]
            public function execute(object $input, object $context): array
            {
                ++$this->calls;

                return ['accepted' => true, 'operation' => 'executed'];
            }
        };

        $hooks = new PipelineHooks(
            schemaValidatorFn: static function (array $decoded, array $schema): void {},
            scopeResolverFn: static fn (OperationRequestEnvelope $envelope, CompiledOperationSpec $spec): ScopeContext => new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: $accountId,
                incarnation: 'acc_1',
                scopeId: $companyId,
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: [$companyId],
                actorId: $actorId,
                activeRoleId: $roleId,
                searchPath: SchemaSearchPath::from('access,ext'),
            ),
            tariffGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            permissionGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void {},
            flsWriteGuardFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void {},
            confirmationGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded, ?string $approvalTicket) use ($jcs): void {
                $expected = 'at1:'.hash('sha256', $jcs->canonicalizeValue($decoded, zeroFloat: true));
                if ($approvalTicket === null || !hash_equals($expected, $approvalTicket)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'confirmation.required',
                        detail: 'Two-phase ConfirmationGate ticket (at1:<jcs_sha256>) is required.',
                        context: ['operation_id' => $spec->operationId, 'expected_prefix' => 'at1:'],
                        httpStatusOverride: 409,
                    );
                }
            },
            rateLimiterFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFenceFn: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): ?OperationResultEnvelope {
                return null;
            },
            idempotencyStoreFn: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, OperationResultEnvelope $result): void {},
            inputHydratorFn: static fn (string $class, array $input): object => (object) $input,
            handlerResolverFn: static fn (string $class): object => $handler,
            flsReadProjectorFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $raw): array => $raw,
            dirtySetSignalerFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            monotonicClockNsFn: static fn (): int => $nowNs,
        );

        return new OperationPipeline($hooks, $db, jcs: $jcs);
    }

    private function createPipelineFakeConnection(): ConnectionInterface
    {
        return new class implements ConnectionInterface {
            public int $level = 0;
            public int $begins = 0;
            public int $commits = 0;
            public int $rollbacks = 0;

            public function table($table, $as = null) { throw new RuntimeException('Not supported.'); }
            public function raw($value) { throw new RuntimeException('Not supported.'); }
            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                if ($query === 'pg_try_advisory_xact_lock') {
                    return ['locked' => true];
                }

                return ['binding_ok' => true, 'backend_pid' => 4242];
            }
            public function scalar($query, $bindings = [], $useReadPdo = true) { return null; }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { yield from []; }
            public function insert($query, $bindings = []) { return true; }
            public function update($query, $bindings = []) { return 0; }
            public function delete($query, $bindings = []) { return 0; }
            public function statement($query, $bindings = []) { return true; }
            public function affectingStatement($query, $bindings = []) { return 0; }
            public function unprepared($query) { return true; }
            public function prepareBindings(array $bindings) { return $bindings; }
            public function transaction(Closure $callback, $attempts = 1) { throw new RuntimeException('Not supported.'); }
            public function beginTransaction() { ++$this->level; ++$this->begins; }
            public function commit() { --$this->level; ++$this->commits; }
            public function rollBack() { $this->level = max(0, $this->level - 1); ++$this->rollbacks; }
            public function transactionLevel() { return $this->level; }
            public function pretend(Closure $callback) { return []; }
            public function getDatabaseName() { return 'fake'; }
        };
    }
}
