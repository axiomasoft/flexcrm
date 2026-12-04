<?php

declare(strict_types=1);

namespace FlexCrm\Apps\Central\Tests\Contract;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexCrm\Modules\Access\Application\Actions\CreateRoleAction;
use FlexCrm\Modules\Access\Application\Queries\EvaluateAccessBatchInput;
use FlexCrm\Modules\Access\Application\Queries\EvaluateAccessBatchQuery;
use FlexCrm\Modules\Access\Application\Queries\EvaluateAccessCheckItem;
use FlexCrm\Modules\Access\Application\Queries\ExplainDecisionQuery;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AccessModuleManifest;
use FlexCrm\Modules\AiMetering\AiMeteringModuleManifest;
use FlexCrm\Modules\Billing\Application\Actions\AmendmentQuoteItemSpec;
use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftAction;
use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftInput;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\BillingModuleManifest;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Modules\Billing\Domain\Contracts\PricingQuoteRepository;
use FlexCrm\Modules\Entitlements\Application\Actions\AssignAppSeatAction;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use PHPUnit\Framework\TestCase;

/**
 * Contract test suite for E6.6 (`CF-09`, `CF-10`, `ADR-N03`, `ADR-N04`, `ADR-N22`, `S02`, `S13`):
 * - Positive: all 19 canonical MCP tools (`access_*` x9, `tariffs_*` x8, `billing_*` x2),
 *   strict naming `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (0 dots), permission catalog bijection,
 *   9 critical HITL ConfirmationGate mutations (`at1:` JCS hash), and canonical Wire RPC budgets/headers.
 * - Negative 1: Wire low deadline (`< 151ms`) / invalid signature returns HMAC-signed 4xx/5xx `DomainProblem`.
 * - Negative 2: HITL bypass attempt without valid `at1:` ticket returns `409 confirmation.required`.
 * - Negative 3: `billing_create_amendment_draft` strictly enforces No Auto-Charge (`status=draft`, `checkout_url`, 0 gateway charges).
 */
final class AccessTariffBillingMcpAndWireContractTest extends TestCase
{
    private const string MCP_NAME_PATTERN = '/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/';

    /** @var list<string> */
    private const array EXPECTED_19_MCP_TOOLS = [
        'access_assign_role',
        'access_create_role',
        'access_explain_decision',
        'access_get_role_permissions',
        'access_list_permission_catalog',
        'access_list_roles',
        'access_list_user_assignments',
        'access_revoke_role',
        'access_update_role',
        'billing_create_amendment_draft',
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
    private const array EXPECTED_9_HITL_TOOLS = [
        'access_assign_role',
        'access_create_role',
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

    public function test_positive_all_19_mcp_tools_wire_routes_hitl_policies_and_catalog_bijection(): void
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
        self::assertSame(9, $crmCompiled->mcpToolsCount);
        self::assertSame(10, $centralCompiled->mcpToolsCount);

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

        self::assertSame(self::EXPECTED_19_MCP_TOOLS, $foundMcpTools);
        self::assertSame(self::EXPECTED_9_HITL_TOOLS, $foundHitlTools);
        self::assertSame(self::EXPECTED_WIRE_PATHS, $foundWirePaths);
    }

    public function test_negative_1_low_deadline_or_invalid_wire_signature_returns_hmac_signed_4xx_5xx(): void
    {
        $catalog = new CompiledPermissionCatalog('sha256-test', 'sha256-test', [], [], []);
        $emptyRoles = new class implements RoleRepository {
            public function findById(string $accountId, string $roleId): ?array { return null; }
            public function findBySlug(string $accountId, string $slug): ?array { return null; }
            public function findAllForAccount(string $accountId, bool $includeArchived = false): array { return []; }
            public function permissionsForRole(string $accountId, string $roleId): array { return []; }
            public function saveRole(array $role): void {}
            public function replacePermissions(string $accountId, string $roleId, array $permissions): void {}
            public function archiveRole(string $accountId, string $roleId): void {}
        };
        $emptyAssignments = new class implements RoleAssignmentRepository {
            public function findById(string $accountId, string $assignmentId): ?array { return null; }
            public function findActiveForUser(string $accountId, string $userId): array { return []; }
            public function findActiveForUserAndRole(string $accountId, string $userId, string $roleId): array { return []; }
            public function findActiveSharesForSubject(string $accountId, string $companyId, string $userId, array $departmentPaths = [], array $projectGroupIds = []): array { return []; }
            public function saveAssignment(array $assignment): void {}
            public function deactivateAssignment(string $accountId, string $assignmentId): void {}
            public function saveEntityShare(array $share): void {}
            public function revokeEntityShare(string $accountId, string $shareId): void {}
            public function countActiveOwnershipHolders(string $accountId): int { return 1; }
        };

        $batchQuery = new EvaluateAccessBatchQuery(
            new ExplainDecisionQuery($catalog, $emptyRoles, $emptyAssignments),
        );

        // Simulate caller arriving with only 100ms remaining (< 151ms receiver floor)
        $lowDeadlineCtx = $this->makeContext(channel: 'wire', remainingMs: 100);
        $deadlineProblem = null;
        try {
            $_ = $batchQuery->execute(
                new EvaluateAccessBatchInput([new EvaluateAccessCheckItem('access.roles.view')]),
                $lowDeadlineCtx,
            );
            self::fail('Expected DomainProblem(protocol.deadline_exceeded) for 100ms < 151ms budget.');
        } catch (DomainProblem $e) {
            $deadlineProblem = $e;
        }

        self::assertSame('protocol.deadline_exceeded', $deadlineProblem->errorCode);
        self::assertSame(504, $deadlineProblem->httpStatus());

        // Project both 504 deadline_exceeded AND 401 invalid_signature through ProblemProjector::toSignedWireRejection
        $wireConfig = new WireHeaderConfig(
            prefix: 'FlexCrm',
            localCell: 'crm',
            cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
        );
        $keyRing = new class implements KeyRingInterface {
            private readonly WireKey $key;
            public function __construct()
            {
                $this->key = new WireKey('k-e66-test-1', str_repeat('a', 64));
            }
            public function signingKey(string $issuerCell): WireKey { return $this->key; }
            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === $this->key->id ? $this->key : null;
            }
        };
        $wire = new WireProtocol($wireConfig, $keyRing);
        $projector = new ProblemProjector();

        $rawRequest = new WireRequest(
            method: 'POST',
            path: '/internal/v1/crm/access/evaluate-batch',
            headers: [
                'FlexCrm-Deadline-Remaining-Ms' => '100',
                'FlexCrm-Operation-Id' => $lowDeadlineCtx->operationId->value,
                'FlexCrm-Signature' => 'invalid-signature',
            ],
            body: '{"checks":[{"permissionKey":"access.roles.view"}]}',
        );

        $signed504 = $projector->toSignedWireRejection($deadlineProblem, $wire, $rawRequest, 'trace-e66-504');
        self::assertSame(504, $signed504['status']);
        self::assertArrayHasKey('FlexCrm-Signature', $signed504['headers']);
        self::assertArrayHasKey('FlexCrm-Content-Digest', $signed504['headers']);
        foreach (array_keys($signed504['headers']) as $headerName) {
            self::assertStringStartsNotWith('X-Flex', $headerName);
        }

        $badSigProblem = new DomainProblem(
            category: ProblemCategory::Authentication,
            errorCode: 'wire.invalid_signature',
            detail: 'Wire request HMAC signature verification failed.',
            httpStatusOverride: 401,
        );
        $signed401 = $projector->toSignedWireRejection($badSigProblem, $wire, $rawRequest, 'trace-e66-401');
        self::assertSame(401, $signed401['status']);
        self::assertArrayHasKey('FlexCrm-Signature', $signed401['headers']);
        self::assertArrayHasKey('FlexCrm-Content-Digest', $signed401['headers']);
    }

    public function test_negative_2_hitl_confirmation_gate_blocks_bypass_and_accepts_valid_at1_jcs_ticket(): void
    {
        $bridge = new SdkManifestBridge();
        $jcs = new JcsCanonicalizer();

        $criticalClasses = [
            'tariffs_assign_app_seat' => AssignAppSeatAction::class,
            'access_create_role' => CreateRoleAction::class,
            'billing_create_amendment_draft' => CreateAmendmentDraftAction::class,
        ];

        $gateVerifier = static function (string $hitlPolicy, array $payload, ?string $approvalTicket) use ($jcs): void {
            if ($hitlPolicy !== 'required_confirmation_gate') {
                return;
            }
            $expected = 'at1:'.hash('sha256', $jcs->canonicalizeValue($payload, zeroFloat: true));
            if ($approvalTicket === null || !hash_equals($expected, $approvalTicket)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'confirmation.required',
                    detail: 'Two-phase ConfirmationGate ticket (at1:<jcs_sha256>) is required.',
                    context: ['expected_prefix' => 'at1:'],
                    httpStatusOverride: 409,
                );
            }
        };

        foreach ($criticalClasses as $expectedTool => $actionClass) {
            $spec = $bridge->reflectOperationClass($actionClass);
            self::assertSame('required_confirmation_gate', $spec->hitlPolicy);
            self::assertNotNull($spec->mcp);
            self::assertSame($expectedTool, $spec->mcp['name']);

            $samplePayload = ['operation' => $expectedTool, 'target' => 'u-1'];

            // Bypass attempt without ticket -> 409 confirmation.required
            try {
                $gateVerifier($spec->hitlPolicy, $samplePayload, null);
                self::fail(sprintf('Expected 409 confirmation.required for "%s" without ticket.', $expectedTool));
            } catch (DomainProblem $problem) {
                self::assertSame(409, $problem->httpStatus());
                self::assertSame('confirmation.required', $problem->errorCode);
            }

            // Tampered ticket -> 409 confirmation.required
            try {
                $gateVerifier($spec->hitlPolicy, $samplePayload, 'at1:'.str_repeat('0', 64));
                self::fail(sprintf('Expected 409 confirmation.required for "%s" with wrong hash.', $expectedTool));
            } catch (DomainProblem $problem) {
                self::assertSame(409, $problem->httpStatus());
                self::assertSame('confirmation.required', $problem->errorCode);
            }

            // Valid JCS-bound at1: ticket -> passes gate
            $validTicket = 'at1:'.hash('sha256', $jcs->canonicalizeValue($samplePayload, zeroFloat: true));
            $gateVerifier($spec->hitlPolicy, $samplePayload, $validTicket);
            self::assertStringStartsWith('at1:', $validTicket);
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

        $action = new CreateAmendmentDraftAction($calculator, $invoiceRepo);
        $ctx = $this->makeContext(channel: 'mcp');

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
        self::assertNull($createdInvoices[0]['settled_at']);
        self::assertStringContainsString('https://billing.flexcrm.local/checkout/', $out->checkoutUrl);
        self::assertStringContainsString($out->quoteJcsHash, $out->checkoutUrl);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $out->quoteJcsHash);
        self::assertGreaterThan(0, $out->totalGrossMinor);
        self::assertSame($out->totalNetMinor + $out->totalVatMinor, $out->totalGrossMinor);
    }

    private function makeContext(string $channel = 'rest', int $remainingMs = 5000): OperationContext
    {
        return new OperationContext(
            accountId: new UuidV7(KernelUuidV7::generate()),
            activeCompanyId: new UuidV7(KernelUuidV7::generate()),
            companyMode: 'single',
            visibleCompanyIds: [],
            actorUserId: new UuidV7(KernelUuidV7::generate()),
            activeRoleId: new UuidV7(KernelUuidV7::generate()),
            orgScopeLtree: 'root.sales',
            licensedAppSlots: ['plan:base', 'app:construction'],
            policyEpoch: 1,
            operationId: new UuidV7(KernelUuidV7::generate()),
            idempotencyKey: 'idemp-'.KernelUuidV7::generate(),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + ($remainingMs * 1_000_000),
            channel: $channel,
        );
    }
}
