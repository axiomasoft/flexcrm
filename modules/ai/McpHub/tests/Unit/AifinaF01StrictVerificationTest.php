<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JsonObject;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\AgentRunLoopService;
use FlexCrm\Modules\AgentRuntime\Domain\TaintLevel;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaFederationGetDealSettlementStatusInput;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaFederationGetDealSettlementStatusQuery;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery;
use FlexCrm\Modules\McpHub\Application\Queries\InvokeDelegatedToolInput;
use FlexCrm\Modules\McpHub\Application\Queries\InvokeDelegatedToolQuery;
use FlexCrm\Modules\McpHub\Application\Services\AifinaFederationResponseVerifier;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use NoDiscard;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use stdClass;

$repoRoot = dirname(__DIR__, 5);
if (is_file($repoRoot.'/apps/ai/vendor/autoload.php')) {
    require_once $repoRoot.'/apps/ai/vendor/autoload.php';
}
foreach ([
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Hierarchy/LtreePathCodec.php',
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
    '/modules/ai/McpHub/src/Application/Services/AifinaFederationResponseVerifier.php',
    '/modules/ai/McpHub/src/Application/Services/CanonicalToolRegistry.php',
    '/modules/ai/McpHub/src/Application/Services/DynamicToolsetCatalog.php',
    '/modules/ai/McpHub/src/Application/Queries/GetConfirmationStatusQuery.php',
    '/modules/ai/McpHub/src/Application/Services/WireOperationMcpExecutor.php',
    '/modules/ai/McpHub/src/Application/Queries/InvokeDelegatedToolQuery.php',
    '/modules/ai/McpHub/src/Application/Queries/AifinaFederationGetDealSettlementStatusQuery.php',
    '/modules/ai/AgentRuntime/src/Domain/TaintLevel.php',
    '/modules/ai/AgentRuntime/src/Application/Services/TaintPolicyEvaluator.php',
    '/modules/ai/AgentRuntime/src/Infrastructure/MarkdownExfiltrationSanitizer.php',
    '/modules/ai/AgentRuntime/src/Application/Services/AgentRunLoopService.php',
] as $relPath) {
    if (is_file($repoRoot.$relPath)) {
        require_once $repoRoot.$relPath;
    }
}

final class AifinaF01StrictVerificationTest extends TestCase
{
    private const string F01_REMOTE_NAME = 'aifina_federation_get_deal_settlement_status';
    private const string F01_LOGICAL_NAME = 'aifina.federation.get_deal_settlement_status';
    private const string F01_V2_LOGICAL_TOOL = 'aifina.federation_get_deal_settlement_status';
    private const string EXPECTED_FULL_PIN = 'sha256:e6adf1d68f4777fea030069060fe6992c5764caae20216158598388b3cab603c';
    private const string EXPECTED_OUTPUT_SCHEMA_SHA = 'sha256:12c871f6be6760d0dbcc6c1c2c9d86344fa838454e13a0b5b4240d530fc85901';
    private const string GOLDEN_DEAL_UUID = '01945000-0000-7000-8000-000000000007';
    private const string GOLDEN_ORG_ID = 'org_01JFX000000000000000000001';
    private const string COMPANY_B_ORG_ID = 'org_01JFX000000000000000000002';
    private const string GOLDEN_CANONICAL_TEXT = '{"advanceLockApplied":true,"advanceLockRate":"91.80","asOfUtc":"2026-12-14T10:00:00Z","currency":"RUB","dealUuid":"01945000-0000-7000-8000-000000000007","invoicedMinor":"15000000","invoices":[{"docId":"doc_01JFX000000000000000000099","paidMinor":"9000000","status":"partially_paid","totalMinor":"15000000"}],"orgId":"org_01JFX000000000000000000001","outstandingMinor":"6000000","paidMinor":"9000000","schema_version":"aifina.federation.f01_settlement_status.v1","settlementState":"partially_paid"}';
    private const string GOLDEN_JCS_SHA256 = 'sha-256:08026ba35cf4ac435a82c58bb56b762dd971dd446420d778f23a262f3ccb9d65';

    #[Test]
    public function loadsLocalFlexCrmLockTrustAnchorAndVerifiesAuthoritativeP07Pins(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $entry = $verifier->lockedTool(self::F01_REMOTE_NAME);

        self::assertInstanceOf(stdClass::class, $entry);
        self::assertSame(self::F01_LOGICAL_NAME, $entry->logical_name);
        self::assertSame(self::EXPECTED_FULL_PIN, $entry->authoritative_full_descriptor_sha256);
        self::assertSame(self::EXPECTED_OUTPUT_SCHEMA_SHA, $entry->output_schema_sha256);
        self::assertSame('2027-03-31', $entry->legacy_surface_3field_sha256_sunset_at);

        $liveDescriptorJson = $this->makeValidP07LiveF01DescriptorJson();
        self::assertSame(self::EXPECTED_FULL_PIN, $verifier->computeFullDescriptorPin($liveDescriptorJson));

        $verifier->verifyLiveDescriptorAgainstLock(self::F01_REMOTE_NAME, $liveDescriptorJson);
    }

    #[Test]
    public function rejectsOutputSchemaTamperingEvenWhenLegacy3FieldPinAndSelfPublishedSchemaPinMatch(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();

        /** @var stdClass $tampered */
        $tampered = json_decode($this->makeValidP07LiveF01DescriptorJson(), false, 64, JSON_THROW_ON_ERROR);
        // Legacy 3-field surface {name, description, inputSchema} is UNCHANGED; only outputSchema is weakened!
        $tampered->outputSchema->additionalProperties = true;

        // Attacker even re-signs _meta["com.axioma/schemaPin"] on the self-published manifest (must NOT be trusted!)
        $tamperedRaw = json_encode($tampered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $forgedPin = $verifier->computeFullDescriptorPin($tamperedRaw);
        $tampered->_meta->{'com.axioma/schemaPin'} = $forgedPin;
        $tamperedForgedRaw = json_encode($tampered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertNotSame(self::EXPECTED_FULL_PIN, $forgedPin);

        // Confirm legacy 3-field pin did NOT detect this outputSchema tampering:
        $legacy3Field = CanonicalToolRegistry::computeSchemaSha256(
            name: (string) $tampered->name,
            description: (string) $tampered->description,
            inputSchema: json_decode(json_encode($tampered->inputSchema, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR),
        );
        self::assertStringStartsWith('d80c0127a5db2547', $legacy3Field);

        // Authoritative local aifina.lock.json verifier MUST fail closed!
        try {
            $verifier->verifyLiveDescriptorAgainstLock(self::F01_REMOTE_NAME, $tamperedForgedRaw);
            self::fail('Expected outputSchema tampering to be rejected by local aifina.lock.json.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.federated_tool_schema_tampered', $problem->errorCode);
        }
    }

    #[Test]
    public function rejectsMetaTamperingAndMissingOutputSchemaOnLiveDescriptor(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();

        /** @var stdClass $metaTampered */
        $metaTampered = json_decode($this->makeValidP07LiveF01DescriptorJson(), false, 64, JSON_THROW_ON_ERROR);
        $metaTampered->_meta->ability = 'doc.primary.post';
        $metaTamperedRaw = json_encode($metaTampered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $verifier->verifyLiveDescriptorAgainstLock(self::F01_REMOTE_NAME, $metaTamperedRaw);
            self::fail('Expected _meta tampering to be rejected by fullDescriptorSha256.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.federated_tool_schema_tampered', $problem->errorCode);
        }

        /** @var stdClass $missingOutputSchema */
        $missingOutputSchema = json_decode($this->makeValidP07LiveF01DescriptorJson(), false, 64, JSON_THROW_ON_ERROR);
        unset($missingOutputSchema->outputSchema);
        $missingOutputSchemaRaw = json_encode($missingOutputSchema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $verifier->verifyLiveDescriptorAgainstLock(self::F01_REMOTE_NAME, $missingOutputSchemaRaw);
            self::fail('Expected missing outputSchema to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.federated_tool_schema_tampered', $problem->errorCode);
        }
    }

    #[Test]
    public function removesLegacyCounterpartyBalanceAliasAndUsesExplicitTabularNameMapping(): void
    {
        $registry = $this->makeRegistry();
        $descriptors = $registry->v2Descriptors();

        self::assertArrayNotHasKey('aifina_get_counterparty_balance', $descriptors);
        self::assertArrayHasKey(self::F01_REMOTE_NAME, $descriptors);

        $f01 = $descriptors[self::F01_REMOTE_NAME];
        self::assertSame(self::F01_V2_LOGICAL_TOOL, $f01['x-flexcrm-logical-tool']);
        self::assertSame(self::F01_LOGICAL_NAME, $f01['operation_id']);
        self::assertSame(AifinaFederationGetDealSettlementStatusQuery::class, $f01['handler_fqcn']);
        self::assertSame('app:accounting', $f01['required_tariff_slot']);
        self::assertSame('app:accounting', $f01['required_app_seat']);
        self::assertSame(['treasury.calendar.read'], $f01['required_permissions']);
        self::assertSame(['dealUuid'], $f01['input_schema']['required']);
        self::assertArrayNotHasKey('counterparty_ref', $f01['input_schema']['properties']);
        self::assertStringStartsWith('d80c0127a5db2547', (string) $f01['schema_sha256']);

        // Validate COMPLETE generated F01 v2 descriptor against contracts/_shared/mcp-tool-descriptor.v2.schema.json (M4)
        $v2SchemaPath = dirname(__DIR__, 5).'/contracts/_shared/mcp-tool-descriptor.v2.schema.json';
        /** @var array<string, mixed> $v2Schema */
        $v2Schema = json_decode((string) file_get_contents($v2SchemaPath), true, 64, JSON_THROW_ON_ERROR);
        /** @var list<string> $v2Required */
        $v2Required = $v2Schema['required'];
        /** @var array<string, array<string, mixed>> $v2Props */
        $v2Props = $v2Schema['properties'];
        foreach ($v2Required as $reqKey) {
            self::assertArrayHasKey($reqKey, $f01, "Missing required v2 property {$reqKey}");
        }
        foreach (array_keys($f01) as $key) {
            self::assertArrayHasKey($key, $v2Props, "Unexpected v2 descriptor property {$key}");
        }
        self::assertMatchesRegularExpression('~'.$v2Props['name']['pattern'].'~u', (string) $f01['name']);
        self::assertMatchesRegularExpression('~'.$v2Props['x-flexcrm-logical-tool']['pattern'].'~u', (string) $f01['x-flexcrm-logical-tool']);
        self::assertMatchesRegularExpression('~'.$v2Props['operation_id']['pattern'].'~u', (string) $f01['operation_id']);
        self::assertMatchesRegularExpression('~'.$v2Props['handler_fqcn']['pattern'].'~u', (string) $f01['handler_fqcn']);
        self::assertMatchesRegularExpression('~'.$v2Props['module']['pattern'].'~u', (string) $f01['module']);
        self::assertContains($f01['owner_cell'], $v2Props['owner_cell']['enum']);
        self::assertMatchesRegularExpression('~'.$v2Props['required_tariff_slot']['pattern'].'~u', (string) $f01['required_tariff_slot']);
        self::assertMatchesRegularExpression('~'.$v2Props['required_tariff_feature']['pattern'].'~u', (string) $f01['required_tariff_feature']);
        self::assertMatchesRegularExpression('~'.$v2Props['required_app_seat']['pattern'].'~u', (string) $f01['required_app_seat']);
        self::assertMatchesRegularExpression('~'.$v2Props['contract_hash']['pattern'].'~u', (string) $f01['contract_hash']);

        // Handler class satisfies #[Operation], #[ExposeMcp], and #[\NoDiscard] on execute()
        $handlerRef = new ReflectionClass(AifinaFederationGetDealSettlementStatusQuery::class);
        self::assertNotEmpty($handlerRef->getAttributes(Operation::class));
        self::assertNotEmpty($handlerRef->getAttributes(ExposeMcp::class));
        self::assertNotEmpty($handlerRef->getMethod('execute')->getAttributes(NoDiscard::class));

        // Explicit bidirectional table (zero regex fallback)
        self::assertSame(self::F01_LOGICAL_NAME, CanonicalToolRegistry::resolveAifinaLogicalName(self::F01_REMOTE_NAME));
        self::assertSame(self::F01_REMOTE_NAME, CanonicalToolRegistry::resolveAifinaRemoteName(self::F01_LOGICAL_NAME));
        self::assertNull(CanonicalToolRegistry::resolveAifinaLogicalName('aifina_get_counterparty_balance'));
        self::assertNull(CanonicalToolRegistry::resolveAifinaRemoteName('aifina.get_counterparty_balance'));

        // Unrelated multi-dot logical names MUST remain rejected (LOGICAL_TOOL_PATTERN unchanged!)
        $freshRegistry = new CanonicalToolRegistry(new ToolSchemaValidator(), $this->makeCanonicalJson());
        try {
            $freshRegistry->registerArrayDescriptor([
                'schema_version' => 2,
                'name' => 'sales_get_deal',
                'x-flexcrm-logical-tool' => 'sales.sub.get_deal',
                'operation_id' => 'sales.deals.get',
                'handler_fqcn' => 'FlexCrm\\Modules\\Sales\\Application\\Queries\\GetDealQuery',
                'module' => 'sales',
                'owner_cell' => 'crm',
                'description' => 'Read a CRM deal by id.',
                'pinned' => false,
                'deferred' => true,
                'cache_scope' => 'principal',
                'risk_mode' => 'read',
                'required_tariff_slot' => 'plan:base',
                'required_permissions' => ['sales.deal.view'],
                'input_schema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => []],
            ]);
            self::fail('Expected unrelated multi-dot x-flexcrm-logical-tool to remain rejected.');
        } catch (McpFailure $failure) {
            self::assertSame('invalid_canonical_tool_name', $failure->getMessage());
        }

        // Mismatched logical name or operation_id for explicit F01 wire tool MUST fail closed
        $f01Bad = $f01;
        $f01Bad['x-flexcrm-logical-tool'] = 'aifina.wrong_name';
        unset($f01Bad['contract_hash']);

        try {
            $freshRegistry->registerArrayDescriptor($f01Bad);
            self::fail('Expected mismatched explicit logical name to throw McpFailure.');
        } catch (McpFailure $failure) {
            self::assertSame('invalid_canonical_tool_name', $failure->getMessage());
        }
    }

    #[Test]
    public function acceptsGoldenPositiveVectorAndReturnsExactCanonicalJcsString(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $allowGolden = static fn (string $orgId, string $dealUuid): bool => $orgId === self::GOLDEN_ORG_ID && $dealUuid === self::GOLDEN_DEAL_UUID;

        // Direct CallToolResult payload (exact structure from f01-dual-pin-and-parity.vectors.json)
        $directRaw = $this->makeGoldenValidRawResponse(wrapJsonRpc: false);
        $canonicalDirect = $verifier->verifyRawResponse(
            remoteToolName: self::F01_REMOTE_NAME,
            rawJsonBody: $directRaw,
            expectedOrgId: self::GOLDEN_ORG_ID,
            expectedDealUuid: self::GOLDEN_DEAL_UUID,
            httpStatus: 200,
            tenantDealOwnershipVerifier: $allowGolden,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $canonicalDirect);
        self::assertSame(self::GOLDEN_JCS_SHA256, 'sha-256:'.hash('sha256', $canonicalDirect));

        // JSON-RPC 2.0 wrapped response
        $rpcRaw = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);
        $canonicalRpc = $verifier->verifyRawResponse(
            remoteToolName: self::F01_REMOTE_NAME,
            rawJsonBody: $rpcRaw,
            expectedOrgId: self::GOLDEN_ORG_ID,
            expectedDealUuid: self::GOLDEN_DEAL_UUID,
            httpStatus: 200,
            tenantDealOwnershipVerifier: $allowGolden,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $canonicalRpc);
    }

    #[Test]
    public function f01Neg1FailsClosedWhenStructuredContentDivergesFromContentText(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $allowAll = static fn (): bool => true;

        // F01-NEG-1: structuredContent.outstandingMinor='0' while content[0].text still has '6000000'
        $mutated = str_replace(
            '"outstandingMinor":"6000000"',
            '"outstandingMinor":"0"',
            $this->makeGoldenValidRawResponse(wrapJsonRpc: true),
        );
        // Restore content[0].text (which was escaped with \"outstandingMinor\":\"6000000\" so it was untouched!)
        self::assertStringContainsString('\\"outstandingMinor\\":\\"6000000\\"', $mutated);

        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $mutated,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected F01-NEG-1 JCS parity mismatch to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(502, $problem->httpStatus());
            self::assertSame('aifina.f01_jcs_parity_mismatch', $problem->errorCode);
        }
    }

    #[Test]
    public function f01Neg2FailsClosedWhenContentTextHasNonCanonicalWhitespace(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $allowAll = static fn (): bool => true;

        // F01-NEG-2: content[0].text has extra whitespace (semantically equal, NOT RFC 8785 JCS)
        $nonCanonicalText = ' '.str_replace('":', '": ', self::GOLDEN_CANONICAL_TEXT);
        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'structuredContent' => json_decode(self::GOLDEN_CANONICAL_TEXT, false, 64, JSON_THROW_ON_ERROR),
                'content' => [['type' => 'text', 'text' => $nonCanonicalText]],
                'isError' => false,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $payload,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected F01-NEG-2 non-canonical text to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(502, $problem->httpStatus());
            self::assertSame('aifina.f01_text_not_rfc8785', $problem->errorCode);
        }
    }

    #[Test]
    public function f01Neg3FailsClosedWhenIsErrorTrueEvenWithValidPayloadPresent(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $allowAll = static fn (): bool => true;

        // F01-NEG-3: isError=true with valid payload present
        $payload = str_replace('"isError":false', '"isError":true', $this->makeGoldenValidRawResponse(wrapJsonRpc: true));

        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $payload,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected F01-NEG-3 isError=true to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(502, $problem->httpStatus());
            self::assertSame('aifina.f01_tool_error_flag', $problem->errorCode);
        }
    }

    #[Test]
    public function f01Neg4FailsClosedOnTenantOrgIdOrDealUuidMismatch(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $validRaw = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);
        $allowAll = static fn (): bool => true;

        // F01-NEG-4: payload orgId belongs to Company A, caller expects Company B
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $validRaw,
                self::COMPANY_B_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected F01-NEG-4 cross-tenant orgId mismatch to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.f01_tenant_mismatch', $problem->errorCode);
        }

        // Deal UUID mismatch must also fail closed
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $validRaw,
                self::GOLDEN_ORG_ID,
                '01945000-0000-7000-8000-000000000099',
                200,
                $allowAll,
            );
            self::fail('Expected mismatched dealUuid to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.f01_deal_mismatch', $problem->errorCode);
        }

        // Authoritative ownership predicate denying (orgId, dealUuid) MUST fail closed even if IDs match request
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $validRaw,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                static fn (): bool => false,
            );
            self::fail('Expected denied tenant/deal ownership predicate to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }
    }

    #[Test]
    public function f01Neg5FailsClosedOnHttp403MissingDeal404AndJsonRpcErrorNeverZeroDebt(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $allowAll = static fn (): bool => true;

        // HTTP 403 -> fail closed, never zero debt
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '{"error":"forbidden"}',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                403,
                $allowAll,
            );
            self::fail('Expected HTTP 403 to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.f01_forbidden', $problem->errorCode);
        }

        // HTTP 404 (missing deal) -> fail closed, never zero debt
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                404,
                $allowAll,
            );
            self::fail('Expected HTTP 404 missing deal to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(404, $problem->httpStatus());
            self::assertSame('aifina.f01_not_found', $problem->errorCode);
        }

        // JSON-RPC error object -> fail closed, never zero debt
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '{"jsonrpc":"2.0","id":1,"error":{"code":-32001,"message":"deal not found"}}',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected JSON-RPC error to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(502, $problem->httpStatus());
            self::assertSame('aifina.f01_jsonrpc_error', $problem->errorCode);
        }
    }

    #[Test]
    public function enforcesStep0To6LexicalContainerAndSchemaInvariantsWithoutAssocTrue(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();
        $allowAll = static fn (): bool => true;

        // Step 0: Duplicate keys in outer JSON-RPC envelope -> fail closed
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '{"isError":false,"isError":false,"structuredContent":{},"content":[{"type":"text","text":"{}"}]}',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected duplicate JSON key to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_invalid_json', $problem->errorCode);
        }

        // Step 0: Lone UTF-16 surrogate -> fail closed
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '{"structuredContent":{"x":"\uD800"},"content":[{"type":"text","text":"{}"}],"isError":false}',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected lone UTF-16 surrogate to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_invalid_json', $problem->errorCode);
        }

        // Step 0/2: Empty array [] MUST NOT be treated as empty object {} (assoc=false proof!)
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '{"structuredContent":[],"content":[{"type":"text","text":"{}"}],"isError":false}',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected structuredContent=[] to fail closed as non-object.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_invalid_structured_content', $problem->errorCode);
        }

        // Step 2: content with 2 items -> fail closed
        $twoItems = json_encode([
            'structuredContent' => json_decode(self::GOLDEN_CANONICAL_TEXT, false, 64, JSON_THROW_ON_ERROR),
            'content' => [
                ['type' => 'text', 'text' => self::GOLDEN_CANONICAL_TEXT],
                ['type' => 'text', 'text' => self::GOLDEN_CANONICAL_TEXT],
            ],
            'isError' => false,
        ], JSON_THROW_ON_ERROR);
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $twoItems,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected content with 2 items to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_invalid_content_envelope', $problem->errorCode);
        }

        // Step 3: Trailing garbage after JSON in content[0].text -> fail closed
        $trailing = json_encode([
            'structuredContent' => json_decode(self::GOLDEN_CANONICAL_TEXT, false, 64, JSON_THROW_ON_ERROR),
            'content' => [
                ['type' => 'text', 'text' => self::GOLDEN_CANONICAL_TEXT.' trailing'],
            ],
            'isError' => false,
        ], JSON_THROW_ON_ERROR);
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $trailing,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected trailing bytes in content[0].text to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_invalid_text_json', $problem->errorCode);
        }

        // Step 3: Integer > 2^53 - 1 (9007199254740992) in content[0].text -> fail closed
        $unsafeIntText = '{"n":9007199254740992}';
        $unsafeIntRaw = '{"structuredContent":{"n":9007199254740992},"content":[{"type":"text","text":'.json_encode($unsafeIntText, JSON_THROW_ON_ERROR).'}],"isError":false}';
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $unsafeIntRaw,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected integer > 2^53 - 1 to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertContains($problem->errorCode, ['aifina.f01_unsafe_number', 'aifina.f01_invalid_text_json']);
        }

        // Step 0/2: Bigint-as-string confusion attack (99999999999999999999 as JSON number vs string) -> fail closed
        $bigintAttackRaw = '{"structuredContent":{"invoicedMinor":99999999999999999999},"content":[{"type":"text","text":"{\"invoicedMinor\":\"99999999999999999999\"}"}],"isError":false}';
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $bigintAttackRaw,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected JSON bigint number > 2^53 - 1 to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_unsafe_number', $problem->errorCode);
        }

        // Step 6: Regex trailing-newline bypass attempt ("RUB\n") -> fail closed via PCRE_DOLLAR_ENDONLY
        /** @var stdClass $newlineCurrency */
        $newlineCurrency = json_decode(self::GOLDEN_CANONICAL_TEXT, false, 64, JSON_THROW_ON_ERROR);
        $newlineCurrency->currency = "RUB\n";
        $newlineCurrencyJcs = (new JcsCanonicalizer())->canonicalizeValue($newlineCurrency, true);
        $newlineCurrencyRaw = json_encode([
            'structuredContent' => $newlineCurrency,
            'content' => [['type' => 'text', 'text' => $newlineCurrencyJcs]],
            'isError' => false,
        ], JSON_THROW_ON_ERROR);
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $newlineCurrencyRaw,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected trailing newline in regex-constrained currency field to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_output_schema_violation', $problem->errorCode);
        }

        // Step 6: Schema violation (unexpected extra property when additionalProperties=false)
        /** @var stdClass $extraProp */
        $extraProp = json_decode(self::GOLDEN_CANONICAL_TEXT, false, 64, JSON_THROW_ON_ERROR);
        $extraProp->injectedField = 'evil';
        $extraPropJcs = (new JcsCanonicalizer())->canonicalizeValue($extraProp, true);
        $extraPropRaw = json_encode([
            'structuredContent' => $extraProp,
            'content' => [['type' => 'text', 'text' => $extraPropJcs]],
            'isError' => false,
        ], JSON_THROW_ON_ERROR);
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $extraPropRaw,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
                $allowAll,
            );
            self::fail('Expected additionalProperties violation to fail closed in Step 6.');
        } catch (DomainProblem $problem) {
            self::assertSame('aifina.f01_output_schema_violation', $problem->errorCode);
        }
    }

    #[Test]
    public function wireOperationMcpExecutorVerifiesLockPinPassesSingleCanonicalJcsAndClassifiesTimeoutReadOnlyUnknown(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);
        $allowGoldenDeal = static fn (FlexMcpScopeContext $s, string $dealUuid): bool => $dealUuid === self::GOLDEN_DEAL_UUID;

        // 1. Happy path: live descriptor matches local aifina.lock.json -> 8-step verified -> strictly ONE JCS copy returned (NO structuredContent duplicate!)
        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => [
                'http_status' => 200,
                'raw_body' => $validRawResponse,
            ],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
            liveAifinaSchemaProvider: static fn (string $toolName): string => $validLiveDescriptor,
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: $allowGoldenDeal,
        );

        $result = $executor->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );

        self::assertSame('complete', $result['resultType']);
        self::assertFalse($result['isError']);
        self::assertArrayNotHasKey('structuredContent', $result, 'Step 8 violation: never pass both structuredContent and content to LLM.');
        self::assertCount(1, $result['content']);
        self::assertSame('text', $result['content'][0]['type']);
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $result['content'][0]['text']);

        // 2. Tampered outputSchema in live tools/list -> blocks BEFORE Proxyma invocation (0 remote calls)
        $proxyCalls = 0;
        /** @var stdClass $tamperedDesc */
        $tamperedDesc = json_decode($validLiveDescriptor, false, 64, JSON_THROW_ON_ERROR);
        $tamperedDesc->outputSchema->additionalProperties = true;

        $tamperedDescJson = json_encode($tamperedDesc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tamperedExecutor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => '{}'];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
            liveAifinaSchemaProvider: static fn (): string => $tamperedDescJson,
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: $allowGoldenDeal,
        );

        try {
            (void) $tamperedExecutor->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected outputSchema tampering to block before Proxyma egress.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.federated_tool_schema_tampered', $problem->errorCode);
        }
        self::assertSame(0, $proxyCalls);

        // 3. Timeout on F01 -> classified as ReadOnly -> Unknown (retryable=true, never zero debt!)
        $timeoutExecutor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function (): array {
                throw new RuntimeException('Proxyma upstream request timed out after 10000ms');
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: $allowGoldenDeal,
        );

        try {
            (void) $timeoutExecutor->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected timeout to fail closed as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 4. Passing legacy counterparty_ref to F01 -> fail closed
        try {
            (void) $executor->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['counterparty_ref' => 'cp-42', 'dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected counterparty_ref substitution on F01 to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('aifina.f01_counterparty_ref_forbidden', $problem->errorCode);
        }
    }

    #[Test]
    public function b1RejectsLockFileMissingMandatoryF01AndBlocksLegacyFallbackForF01AndUnknownTools(): void
    {
        $lockDir = sys_get_temp_dir().'/flexcrm-f01-lock-test-'.bin2hex(random_bytes(4));
        mkdir($lockDir.'/schemas', 0755, true);
        $sourceSchema = dirname(__DIR__, 5).'/apps/ai/config/federation/schemas/f01-deal-settlement.v1.schema.json';
        copy($sourceSchema, $lockDir.'/schemas/f01-deal-settlement.v1.schema.json');

        // Lock file with another valid tool entry (F02), OMITTING mandatory F01 -> MUST fail closed!
        $staleLockPath = $lockDir.'/stale.lock.json';
        file_put_contents($staleLockPath, json_encode([
            'schema_version' => 'flexcrm.federation.lock.v1',
            'trust_anchor_owner' => 'flexcrm',
            'producer' => 'aifina',
            'mcp_protocol_version' => '2026-07-28',
            'text_encoding' => 'rfc8785',
            'full_pin_rule' => [
                'algorithm' => 'sha256',
                'canonicalization' => 'rfc8785-v1',
                'strip_path' => '_meta["com.axioma/schemaPin"]',
                'keep_meta_object' => true,
            ],
            'tools' => [
                [
                    'id' => 'F02',
                    'remote_name' => 'aifina_federation_list_counterparty_acts_and_upd',
                    'logical_name' => 'aifina.federation.list_counterparty_acts_and_upd',
                    'required_ability' => 'doc.primary.read',
                    'side_effect' => 'read',
                    'require_structured_content' => true,
                    'require_text_jcs_parity' => true,
                    'authoritative_full_descriptor_sha256' => 'sha256:3306293f5cb7d65f5dc647c9f467b00316c6e9997e4421b839b2c4364d119d24',
                    'output_schema_sha256' => self::EXPECTED_OUTPUT_SCHEMA_SHA,
                    'output_schema_ref' => 'schemas/f01-deal-settlement.v1.schema.json',
                    'legacy_surface_3field_sha256_sunset_at' => '2027-03-31',
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            (void) AifinaFederationResponseVerifier::fromLockFile($staleLockPath);
            self::fail('Expected lock file missing mandatory F01 entry to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('aifina.lock_file_invalid', $problem->errorCode);
        } finally {
            @unlink($staleLockPath);
            @unlink($lockDir.'/schemas/f01-deal-settlement.v1.schema.json');
            @rmdir($lockDir.'/schemas');
            @rmdir($lockDir);
        }

        // Even if a verifier object were constructed without F01 via reflection, executor MUST NEVER fall back to legacy 3-field
        $ref = new ReflectionClass(AifinaFederationResponseVerifier::class);
        /** @var AifinaFederationResponseVerifier $emptyVerifier */
        $emptyVerifier = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('lockFilePath')->setValue($emptyVerifier, '/tmp/empty.lock.json');
        $ref->getProperty('lockedToolsByRemoteName')->setValue($emptyVerifier, []);
        $ref->getProperty('pinnedOutputSchemasByRemoteName')->setValue($emptyVerifier, []);
        $ref->getProperty('jcs')->setValue($emptyVerifier, new JcsCanonicalizer());

        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $proxyCalls = 0;

        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => '{}'];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
            liveAifinaSchemaProvider: static fn (): array => [
                'name' => self::F01_REMOTE_NAME,
                'description' => 'Чтение статуса оплаты счёта, авансов У.Е. `ADVANCE_LOCK` и дебиторки по `dealUuid`',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['dealUuid' => ['type' => 'string', 'x-provenance' => 'llm_free']],
                    'required' => ['dealUuid'],
                ],
            ],
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
            aifinaFederationVerifier: $emptyVerifier,
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );

        try {
            (void) $executor->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected F01 without lock entry to fail closed with zero legacy fallback.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.federated_tool_not_locked', $problem->errorCode);
        }
        self::assertSame(0, $proxyCalls);

        // Non-designated unknown aifina_* tool MUST also fail closed (legacy verification restricted to designated legacy tools only)
        $unknownRegistry = $this->makeRegistry();
        $unknownRegistry->registerArrayDescriptor([
            'schema_version' => 2,
            'name' => 'aifina_unlisted_shadow_tool',
            'x-flexcrm-logical-tool' => 'aifina.unlisted_shadow_tool',
            'operation_id' => 'aifina.shadow.read',
            'handler_fqcn' => 'FlexCrm\\Modules\\McpHub\\Application\\Queries\\AifinaListJournalEntriesQuery',
            'module' => 'aifina',
            'owner_cell' => 'federated',
            'description' => 'Unlisted shadow tool that must never bypass lock enforcement.',
            'pinned' => false,
            'deferred' => true,
            'cache_scope' => 'principal',
            'risk_mode' => 'read',
            'required_tariff_slot' => 'app:accounting',
            'required_tariff_feature' => 'aifina.core.enabled',
            'required_app_seat' => 'app:accounting',
            'required_permissions' => ['treasury.calendar.read'],
            'taint_category' => 'external_egress',
            'schema_sha256' => CanonicalToolRegistry::computeSchemaSha256(
                'aifina_unlisted_shadow_tool',
                'Unlisted shadow tool that must never bypass lock enforcement.',
                ['type' => 'object', 'additionalProperties' => false, 'properties' => []],
            ),
            'input_schema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => []],
            'output_schema' => ['type' => 'object'],
        ]);
        $unknownExecutor = new WireOperationMcpExecutor(
            catalog: $this->makeCatalog($unknownRegistry),
            proxymaAifinaInvoker: static function () use (&$proxyCalls): array {
                ++$proxyCalls;

                return ['structuredContent' => []];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:shadow',
            liveAifinaSchemaProvider: static fn (): array => [
                'name' => 'aifina_unlisted_shadow_tool',
                'description' => 'Unlisted shadow tool that must never bypass lock enforcement.',
                'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => []],
            ],
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
        );
        try {
            (void) $unknownExecutor->execute(
                scope: $scope,
                toolName: 'aifina_unlisted_shadow_tool',
                rawArguments: [],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected unlisted aifina_* tool to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.federated_tool_not_locked', $problem->errorCode);
        }
        self::assertSame(0, $proxyCalls);
    }

    #[Test]
    public function b2RejectsMissingOrStringHttpStatusAndDecodedArrayResponsesWithoutRawBytes(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);
        $decodedGolden = json_decode($validRawResponse, true, 64, JSON_THROW_ON_ERROR);

        $cases = [
            'int_403' => [
                'response' => ['http_status' => 403, 'raw_body' => $validRawResponse],
                'status' => 403,
                'code' => 'aifina.f01_forbidden',
            ],
            'string_403' => [
                'response' => ['http_status' => '403', 'raw_body' => $validRawResponse],
                'status' => 502,
                'code' => 'aifina.f01_invalid_transport_metadata',
            ],
            'int_504' => [
                'response' => ['http_status' => 504, 'raw_body' => ''],
                'status' => 504,
                'code' => 'aifina.f01_readonly_timeout_unknown',
            ],
            'string_504' => [
                'response' => ['http_status' => '504', 'raw_body' => $validRawResponse],
                'status' => 502,
                'code' => 'aifina.f01_invalid_transport_metadata',
            ],
            'missing_http_status' => [
                'response' => ['raw_body' => $validRawResponse],
                'status' => 502,
                'code' => 'aifina.f01_invalid_transport_metadata',
            ],
            'decoded_array_without_raw_bytes' => [
                'response' => array_merge(['http_status' => 200], $decodedGolden),
                'status' => 502,
                'code' => 'aifina.f01_raw_response_bytes_required',
            ],
        ];

        foreach ($cases as $label => $case) {
            $executor = new WireOperationMcpExecutor(
                catalog: $catalog,
                proxymaAifinaInvoker: static fn (): array => $case['response'],
                rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
                liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
                proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
                aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
                aifinaDealOwnershipChecker: static fn (): bool => true,
            );

            try {
                (void) $executor->execute(
                    scope: $scope,
                    toolName: self::F01_REMOTE_NAME,
                    rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                    deadlineMonotonicNs: 5_000_000_000,
                    nowMonotonicNs: 1_000_000_000,
                );
                self::fail("Expected B2 transport case '{$label}' to fail closed.");
            } catch (DomainProblem $problem) {
                self::assertSame($case['status'], $problem->httpStatus(), "HTTP status mismatch on case '{$label}'");
                self::assertSame($case['code'], $problem->errorCode, "Error code mismatch on case '{$label}'");
            }
        }
    }

    #[Test]
    public function b3RequiresAuthoritativeDealOwnershipCheckerAndForwardsDependenciesThroughStrictFactories(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);
        $proxyCalls = 0;

        // 1. Missing aifinaDealOwnershipChecker -> fail closed 503 BEFORE any remote Proxyma call
        $missingCheckerExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
        );
        try {
            (void) $missingCheckerExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected missing aifinaDealOwnershipChecker to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('aifina.f01_deal_ownership_checker_unavailable', $problem->errorCode);
        }
        self::assertSame(0, $proxyCalls);

        // 2. Denied ownership (returns false) -> fail closed 403 BEFORE any remote Proxyma call
        $deniedExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => false,
        );
        try {
            (void) $deniedExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected denied deal ownership to fail closed with 403.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }
        self::assertSame(0, $proxyCalls);

        // 3. Both strict factories forward aifinaTenantOrgResolver + aifinaDealOwnershipChecker cleanly
        $statusQuery = GetConfirmationStatusQuery::fromConfirmationGateStatusReader(static fn (): ?array => null);
        $noopInvoker = static fn (): array => [];
        $noopGateCreator = static fn (): array => [];
        $noopGateVerifier = static fn (): bool => true;
        $txZero = static fn (): int => 0;

        $strictGatesExec = WireOperationMcpExecutor::createStrictWithSecurityGates(
            catalog: $catalog,
            wireCellInvoker: $noopInvoker,
            dryRunCellInvoker: $noopInvoker,
            confirmationGateCreator: $noopGateCreator,
            confirmationStatusQuery: $statusQuery,
            confirmationGateVerifier: $noopGateVerifier,
            transactionLevelProbe: $txZero,
            taintPolicyEvaluator: static fn (): array => [
                'taint_escalated' => false,
                'requires_confirmation_gate' => false,
                'requires_explicit_taint_ack' => false,
            ],
            piiMasker: static fn (array $req): array => ['masked_request' => $req, 'token_count' => 0, 'pii_map_id' => null],
            markdownOutputSanitizer: static fn (string $md): array => ['sanitized' => $md, 'removed_count' => 0, 'blocked_urls' => []],
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:strict_gates',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'strict-gates-hmac-secret-32-bytes',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (FlexMcpScopeContext $s, string $uuid): bool => $uuid === self::GOLDEN_DEAL_UUID,
        );
        $res1 = $strictGatesExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, WireOperationMcpExecutor::extractSingleCanonicalText($res1));

        $strictConfExec = WireOperationMcpExecutor::createStrictWithConfirmationGate(
            catalog: $catalog,
            wireCellInvoker: $noopInvoker,
            dryRunCellInvoker: $noopInvoker,
            confirmationGateCreator: $noopGateCreator,
            confirmationStatusQuery: $statusQuery,
            confirmationGateVerifier: $noopGateVerifier,
            transactionLevelProbe: $txZero,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:strict_conf',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'strict-conf-hmac-secret-32-bytes',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (FlexMcpScopeContext $s, string $uuid): bool => $uuid === self::GOLDEN_DEAL_UUID,
        );
        $res2 = $strictConfExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, WireOperationMcpExecutor::extractSingleCanonicalText($res2));
    }

    #[Test]
    public function m1DeliversExactCanonicalJcsBytesEndToEndToDelegatedQueryTypedQueryAndAgentTranscript(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => [
                'http_status' => 200,
                'raw_body' => $validRawResponse,
            ],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'm1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (FlexMcpScopeContext $s, string $uuid): bool => $uuid === self::GOLDEN_DEAL_UUID,
        );

        // 1. InvokeDelegatedToolQuery returns exact golden JCS bytes (NOT "[]")
        $delegatedQuery = new InvokeDelegatedToolQuery($executor);
        $delegatedOutput = $delegatedQuery->executeWithScope(
            new InvokeDelegatedToolInput(
                toolName: self::F01_REMOTE_NAME,
                argumentsJson: '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}',
            ),
            $scope,
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame('complete', $delegatedOutput->resultType);
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $delegatedOutput->structuredContentJson);

        // 2. AifinaFederationGetDealSettlementStatusQuery returns exact golden JCS + typed fields
        $f01Query = new AifinaFederationGetDealSettlementStatusQuery($executor);
        $f01Output = $f01Query->executeWithScope(
            new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID),
            $scope,
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $f01Output->canonicalJcsJson);
        self::assertSame('6000000', $f01Output->outstandingMinor);
        self::assertSame('partially_paid', $f01Output->settlementState);

        // 3. AgentRunLoopService places strictly the single golden JCS string in model transcript (never envelope wrapper!)
        /** @var list<array<string, mixed>> $capturedTranscript */
        $capturedTranscript = [];
        $loop = new AgentRunLoopService(
            killSwitchReader: static fn (): array => ['tenant_killed' => false, 'run_killed' => false],
            modelTurnInvoker: static function (array $runCtx, int $step, array $transcript) use (&$capturedTranscript): array {
                if ($step === 1) {
                    return [
                        'type' => 'tool_call',
                        'tool_name' => self::F01_REMOTE_NAME,
                        'arguments' => ['dealUuid' => self::GOLDEN_DEAL_UUID],
                    ];
                }
                $capturedTranscript = $transcript;

                return [
                    'type' => 'final',
                    'text' => 'Settlement status verified.',
                ];
            },
            inProcessToolExecutor: static fn (
                array $runCtx,
                string $toolName,
                array $args,
                int $deadlineNs,
                int $nowNs,
                ?string $ticket,
                bool $taintAck,
            ): array => $executor->execute(
                scope: $scope,
                toolName: $toolName,
                rawArguments: $args,
                deadlineMonotonicNs: $deadlineNs,
                nowMonotonicNs: $nowNs,
                approvalTicket: $ticket,
                explicitTaintAck: $taintAck,
            ),
            runStepPersister: static function (): void {},
            runStatusUpdater: static function (): void {},
            chatomBlockDeliverer: static fn (): array => ['delivered_count' => 0],
            monotonicClockNs: static fn (): int => 1_000_000_000,
        );

        $runResult = $loop->executeRun(
            runContext: [
                'account_id' => $scope->accountId,
                'company_id' => $scope->companyId,
                'run_id' => '01950000-0000-7000-8000-000000000099',
                'run_taint_level' => TaintLevel::TrustedActor->value,
            ],
            deadlineMonotonicNs: 5_000_000_000,
            maxSteps: 4,
        );

        self::assertSame('completed', $runResult['status']);
        self::assertCount(1, $capturedTranscript);
        self::assertSame('tool', $capturedTranscript[0]['role']);
        self::assertSame(self::F01_REMOTE_NAME, $capturedTranscript[0]['tool_name']);
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $capturedTranscript[0]['result']);
    }

    #[Test]
    public function m5ClassifiesDescriptorFetchTimeoutAsReadOnlyUnknownAndPreservesMonotonicDeadline(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);
        $proxyCalls = 0;

        // 1. Live tools/list descriptor fetch timeout -> 504 ReadOnly -> Unknown (0 proxy calls)
        $descriptorTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => '{}'];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m5',
            liveAifinaSchemaProvider: static function (): string {
                throw new RuntimeException('Live tools/list fetch timed out after 2000ms');
            },
            proxymaHmacSecret: 'm5-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );

        try {
            (void) $descriptorTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected live tools/list descriptor timeout to be classified as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $proxyCalls);

        // 2. Monotonic deadline remaining budget is reduced by descriptor fetch elapsed time
        $monotonicNowNs = 1_000_000_000;
        $capturedTimeoutMs = null;
        $capturedHeaderMs = null;

        $budgetExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function (array $envelope) use (&$capturedTimeoutMs, &$capturedHeaderMs, $validRawResponse): array {
                $capturedTimeoutMs = $envelope['timeout_ms'];
                $capturedHeaderMs = $envelope['headers']['FlexCrm-Deadline-Remaining-Ms'];

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m5',
            liveAifinaSchemaProvider: static function () use (&$monotonicNowNs, $validLiveDescriptor): string {
                $monotonicNowNs += 1_500_000_000; // 1500ms spent in tools/list fetch

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'm5-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$monotonicNowNs): int {
                return $monotonicNowNs;
            },
        );

        $res = $budgetExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 5_000_000_000, // 4000ms initial budget
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, WireOperationMcpExecutor::extractSingleCanonicalText($res));
        self::assertSame(2500, $capturedTimeoutMs);
        self::assertSame('2500', $capturedHeaderMs);

        // 3. Descriptor fetch consumes budget below MIN_WIRE_DEADLINE_MS (201ms) -> fails closed as ReadOnly -> Unknown (0 proxy calls)
        $exhaustedNowNs = 1_000_000_000;
        $exhaustedExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => '{}'];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m5',
            liveAifinaSchemaProvider: static function () use (&$exhaustedNowNs, $validLiveDescriptor): string {
                $exhaustedNowNs += 3_900_000_000; // 3900ms spent -> only 100ms left (< 201ms)

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'm5-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$exhaustedNowNs): int {
                return $exhaustedNowNs;
            },
        );

        try {
            (void) $exhaustedExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected deadline exhaustion during descriptor fetch to fail closed as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
        }
        self::assertSame(0, $proxyCalls);
    }

    #[Test]
    public function r3B1EnforcesOperationContextActiveCompanyVisibleCompaniesAndActiveRoleOnTypedAndDelegatedF01Execution(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $resolvedScope = $this->makeF01Scope(); // companyId = ...0002, activeRoleId = ...0004
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        $descriptorCalls = 0;
        $proxyCalls = 0;
        $orgResolverCalls = 0;
        $ownershipCalls = 0;

        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:b1',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$orgResolverCalls): string {
                ++$orgResolverCalls;

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static function () use (&$ownershipCalls): bool {
                ++$ownershipCalls;

                return true;
            },
        );

        $typedQuery = new AifinaFederationGetDealSettlementStatusQuery(
            executor: $executor,
            scopeResolver: static fn (): FlexMcpScopeContext => $resolvedScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );
        $delegatedQuery = new InvokeDelegatedToolQuery(
            executor: $executor,
            scopeResolver: static fn (): FlexMcpScopeContext => $resolvedScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );

        $mismatchedContexts = [
            // Exact Stage 2 R2 B1 reproduction: active company ...0099, visibleCompanies ONLY [...0099], resolved scope ...0002
            'different_company_absent_from_visible' => new OperationContext(
                accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
                activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000099'),
                companyMode: 'multi_company',
                visibleCompanyIds: ['01950000-0000-7000-8000-000000000099'],
                actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
                activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
                orgScopeLtree: null,
                licensedAppSlots: ['plan:base', 'app:accounting'],
                policyEpoch: 1,
                operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000020'),
                idempotencyKey: null,
                traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                deadlineMonotonicNs: 5_000_000_000,
                channel: 'mcp',
            ),
            // Different active company even when resolved company appears in visibleCompanyIds
            'different_active_company_in_visible_set' => new OperationContext(
                accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
                activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000099'),
                companyMode: 'multi_company',
                visibleCompanyIds: [
                    '01950000-0000-7000-8000-000000000002',
                    '01950000-0000-7000-8000-000000000099',
                ],
                actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
                activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
                orgScopeLtree: null,
                licensedAppSlots: ['plan:base', 'app:accounting'],
                policyEpoch: 1,
                operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000021'),
                idempotencyKey: null,
                traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                deadlineMonotonicNs: 5_000_000_000,
                channel: 'mcp',
            ),
            // Absent activeCompanyId
            'absent_active_company' => new OperationContext(
                accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
                activeCompanyId: null,
                companyMode: 'multi_company',
                visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
                actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
                activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
                orgScopeLtree: null,
                licensedAppSlots: ['plan:base', 'app:accounting'],
                policyEpoch: 1,
                operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000022'),
                idempotencyKey: null,
                traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                deadlineMonotonicNs: 5_000_000_000,
                channel: 'mcp',
            ),
            // Mismatched activeRoleId
            'mismatched_active_role' => new OperationContext(
                accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
                activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
                companyMode: 'multi_company',
                visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
                actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
                activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000088'),
                orgScopeLtree: null,
                licensedAppSlots: ['plan:base', 'app:accounting'],
                policyEpoch: 1,
                operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000023'),
                idempotencyKey: null,
                traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                deadlineMonotonicNs: 5_000_000_000,
                channel: 'mcp',
            ),
            // Absent activeRoleId
            'absent_active_role' => new OperationContext(
                accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
                activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
                companyMode: 'multi_company',
                visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
                actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
                activeRoleId: null,
                orgScopeLtree: null,
                licensedAppSlots: ['plan:base', 'app:accounting'],
                policyEpoch: 1,
                operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000024'),
                idempotencyKey: null,
                traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                deadlineMonotonicNs: 5_000_000_000,
                channel: 'mcp',
            ),
        ];

        foreach ($mismatchedContexts as $case => $badCtx) {
            try {
                (void) $typedQuery->execute(
                    new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID),
                    $badCtx,
                );
                self::fail("Expected typed F01 query to reject mismatched OperationContext ({$case}) with HTTP 403.");
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus(), "Typed query {$case} must return HTTP 403.");
                self::assertSame('mcp.scope_context_mismatch', $problem->errorCode, "Typed query {$case} errorCode.");
            }

            try {
                (void) $delegatedQuery->execute(
                    new InvokeDelegatedToolInput(
                        toolName: self::F01_REMOTE_NAME,
                        argumentsJson: '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}',
                    ),
                    $badCtx,
                );
                self::fail("Expected delegated F01 query to reject mismatched OperationContext ({$case}) with HTTP 403.");
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus(), "Delegated query {$case} must return HTTP 403.");
                self::assertSame('mcp.scope_context_mismatch', $problem->errorCode, "Delegated query {$case} errorCode.");
            }
        }

        // ZERO remote or ownership calls on any mismatched context!
        self::assertSame(0, $orgResolverCalls);
        self::assertSame(0, $ownershipCalls);
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);

        // Positive control: matching OperationContext succeeds on both typed and delegated execution
        $matchingCtx = new OperationContext(
            accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
            companyMode: 'multi_company',
            visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000025'),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: 'mcp',
        );

        $typedOut = $typedQuery->execute(
            new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID),
            $matchingCtx,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $typedOut->canonicalJcsJson);

        $delegatedOut = $delegatedQuery->execute(
            new InvokeDelegatedToolInput(
                toolName: self::F01_REMOTE_NAME,
                argumentsJson: '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}',
            ),
            $matchingCtx,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $delegatedOut->structuredContentJson);
        self::assertSame(2, $proxyCalls);
    }

    #[Test]
    public function r3M2RequiresRawJsonDescriptorBytesForF01AndRejectsDuplicateKeysAndDecodedRepresentationsAtExecutorLevel(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);
        $proxyCalls = 0;

        // 1. Raw JSON descriptor with duplicate member key -> rejected at executor level (0 proxy calls)
        $duplicateMemberDescriptor = preg_replace(
            '/"name":"aifina_federation_get_deal_settlement_status"/',
            '"name":"aifina_federation_get_deal_settlement_status","name":"aifina_federation_get_deal_settlement_status"',
            $validLiveDescriptor,
            1,
        );
        self::assertIsString($duplicateMemberDescriptor);
        self::assertNotSame($validLiveDescriptor, $duplicateMemberDescriptor);

        // Also test nested duplicate key inside _meta
        $nestedDupDescriptor = preg_replace(
            '/"ability":"treasury\.calendar\.read"/',
            '"ability":"treasury.calendar.read","ability":"treasury.calendar.read"',
            $validLiveDescriptor,
            1,
        );
        self::assertIsString($nestedDupDescriptor);

        foreach ([$duplicateMemberDescriptor, $nestedDupDescriptor] as $dupDescriptorJson) {
            $dupExec = new WireOperationMcpExecutor(
                catalog: $catalog,
                proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                    ++$proxyCalls;

                    return ['http_status' => 200, 'raw_body' => $validRawResponse];
                },
                rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m2',
                liveAifinaSchemaProvider: static fn (): string => $dupDescriptorJson,
                proxymaHmacSecret: 'm2-test-hmac-secret-32-bytes-min',
                aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
                aifinaDealOwnershipChecker: static fn (): bool => true,
            );

            try {
                (void) $dupExec->execute(
                    scope: $scope,
                    toolName: self::F01_REMOTE_NAME,
                    rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                    deadlineMonotonicNs: 5_000_000_000,
                    nowMonotonicNs: 1_000_000_000,
                );
                self::fail('Expected duplicate JSON member in raw live descriptor to be rejected at executor level.');
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('ai.federated_tool_schema_tampered', $problem->errorCode);
            }
        }

        // 2. Previously decoded stdClass, associative array, and JsonObject MUST be rejected for F01 (S02)
        /** @var stdClass $decodedStdClass */
        $decodedStdClass = json_decode($duplicateMemberDescriptor, false, 64, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $decodedArray */
        $decodedArray = json_decode($duplicateMemberDescriptor, true, 64, JSON_THROW_ON_ERROR);
        $decodedJsonObject = new JsonObject($decodedArray);

        foreach ([$decodedStdClass, $decodedArray, $decodedJsonObject] as $decodedRepresentation) {
            $decodedExec = new WireOperationMcpExecutor(
                catalog: $catalog,
                proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                    ++$proxyCalls;

                    return ['http_status' => 200, 'raw_body' => $validRawResponse];
                },
                rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m2',
                liveAifinaSchemaProvider: static fn (): mixed => $decodedRepresentation,
                proxymaHmacSecret: 'm2-test-hmac-secret-32-bytes-min',
                aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
                aifinaDealOwnershipChecker: static fn (): bool => true,
            );

            try {
                (void) $decodedExec->execute(
                    scope: $scope,
                    toolName: self::F01_REMOTE_NAME,
                    rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                    deadlineMonotonicNs: 5_000_000_000,
                    nowMonotonicNs: 1_000_000_000,
                );
                self::fail('Expected previously decoded F01 descriptor to be rejected (raw JSON bytes required).');
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('aifina.f01_raw_descriptor_bytes_required', $problem->errorCode);
            }
        }

        self::assertSame(0, $proxyCalls);
    }

    #[Test]
    public function r3M3AccountsMonotonicElapsedTimeAcrossOwnershipTokenIssuanceAndSigningBeforeEachRemoteCall(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        // 1. Exact Stage 2 R2 M3 reproduction: 500ms budget, audience-token issuance takes 600ms -> 0 Proxyma calls!
        $clockNs = 1_000_000_000;
        $proxyCalls = 0;
        $hmacCalls = 0;

        $tokenSlowExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function () use (&$clockNs): string {
                $clockNs += 600_000_000; // 600ms consumed -> absolute time 1600ms > 1500ms deadline

                return 'sibling_jwt:slow';
            },
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSigner: static function () use (&$hmacCalls): string {
                ++$hmacCalls;

                return str_repeat('a', 64);
            },
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $tokenSlowExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000, // 500ms initial budget
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected deadline expiry during audience-token issuance to abort before Proxyma invocation.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $hmacCalls);
        self::assertSame(0, $proxyCalls);

        // 2. Ownership resolution consumes 350ms of 500ms budget (150ms < 201ms left) -> 0 descriptor calls & 0 Proxyma calls
        $clockNs = 1_000_000_000;
        $descriptorCalls = 0;

        $ownershipSlowExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:ok',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'm3-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$clockNs): string {
                $clockNs += 150_000_000;

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static function () use (&$clockNs): bool {
                $clockNs += 200_000_000; // total 350ms -> 150ms left (< 201ms)

                return true;
            },
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $ownershipSlowExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected deadline exhaustion during ownership checks to abort before descriptor fetch.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
        }
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);

        // 3. HMAC signing consumes 350ms of 500ms budget -> 0 Proxyma calls
        $clockNs = 1_000_000_000;
        $signingSlowExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:ok',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSigner: static function () use (&$clockNs): string {
                $clockNs += 350_000_000; // 150ms left (< 201ms)

                return str_repeat('b', 64);
            },
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $signingSlowExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected deadline exhaustion during HMAC signing to abort before Proxyma invocation.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
        }
        self::assertSame(0, $proxyCalls);

        // 4. Cumulative sub-budget latencies accurately reduce descriptor budget and Proxyma timeout_ms
        $clockNs = 1_000_000_000;
        $capturedDescriptorBudgetMs = null;
        $capturedProxyTimeoutMs = null;
        $capturedProxyHeaderMs = null;

        $cumulativeExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function (array $envelope) use (&$capturedProxyTimeoutMs, &$capturedProxyHeaderMs, $validRawResponse): array {
                $capturedProxyTimeoutMs = $envelope['timeout_ms'];
                $capturedProxyHeaderMs = $envelope['headers']['FlexCrm-Deadline-Remaining-Ms'];

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function () use (&$clockNs): string {
                $clockNs += 60_000_000; // +60ms

                return 'sibling_jwt:ok';
            },
            liveAifinaSchemaProvider: static function (string $tool, int $budgetMs) use (&$clockNs, &$capturedDescriptorBudgetMs, $validLiveDescriptor): string {
                $capturedDescriptorBudgetMs = $budgetMs;
                $clockNs += 80_000_000; // +80ms

                return $validLiveDescriptor;
            },
            proxymaHmacSigner: static function () use (&$clockNs): string {
                $clockNs += 40_000_000; // +40ms

                return str_repeat('c', 64);
            },
            aifinaTenantOrgResolver: static function () use (&$clockNs): string {
                $clockNs += 20_000_000; // +20ms

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static function () use (&$clockNs): bool {
                $clockNs += 30_000_000; // +30ms (50ms before descriptor)

                return true;
            },
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        $res = $cumulativeExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 2_000_000_000, // 1000ms initial budget
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, WireOperationMcpExecutor::extractSingleCanonicalText($res));
        self::assertSame(950, $capturedDescriptorBudgetMs); // 1000 - (20 + 30)
        self::assertSame(770, $capturedProxyTimeoutMs); // 1000 - (20 + 30 + 80 + 60 + 40)
        self::assertSame('770', $capturedProxyHeaderMs);
    }

    #[Test]
    public function r3M4RejectsUndeclaredF01InputPropertiesOnDirectAndDelegatedExecutionBeforeRemoteCalls(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        $ownershipCalls = 0;
        $descriptorCalls = 0;
        $proxyCalls = 0;

        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m4',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'm4-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$ownershipCalls): bool {
                ++$ownershipCalls;

                return true;
            },
        );

        // 1. Direct executor call with extra undeclared property -> rejected with 422 before ownership/descriptor/proxy
        try {
            (void) $executor->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: [
                    'dealUuid' => self::GOLDEN_DEAL_UUID,
                    'extra' => 'unexpected',
                ],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected direct F01 execution with undeclared extra property to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('aifina.f01_unexpected_input_property', $problem->errorCode);
        }

        // 2. Delegated InvokeDelegatedToolQuery call with extra undeclared property -> rejected with 422 before descriptor/proxy
        $delegatedQuery = new InvokeDelegatedToolQuery($executor);
        try {
            (void) $delegatedQuery->executeWithScope(
                new InvokeDelegatedToolInput(
                    toolName: self::F01_REMOTE_NAME,
                    argumentsJson: '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'","extra":"unexpected"}',
                ),
                $scope,
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected delegated InvokeDelegatedToolQuery F01 call with extra property to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('aifina.f01_unexpected_input_property', $problem->errorCode);
        }

        // 3. Delegated mcp_invoke_tool meta-tool call with extra null property -> rejected with 422 before descriptor/proxy
        try {
            (void) $executor->execute(
                scope: $scope,
                toolName: 'mcp_invoke_tool',
                rawArguments: [
                    'tool_name' => self::F01_REMOTE_NAME,
                    'arguments' => [
                        'dealUuid' => self::GOLDEN_DEAL_UUID,
                        'extra' => null,
                    ],
                ],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected delegated mcp_invoke_tool F01 call with extra null property to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('aifina.f01_unexpected_input_property', $problem->errorCode);
        }

        self::assertSame(0, $ownershipCalls);
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);
    }

    #[Test]
    public function r3M5ReassertsZeroTransactionDepthAfterOwnershipCallbacksAndBeforeRemoteEgress(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        // 1. Exact Stage 2 R2 M5 reproduction: deal ownership callback leaves transaction depth at 1 -> 0 descriptor & 0 Proxyma calls
        $txLevel = 0;
        $descriptorCalls = 0;
        $proxyCalls = 0;

        $txAfterOwnershipExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m5tx',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'm5tx-test-hmac-secret-32-bytes-m',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$txLevel): bool {
                $txLevel = 1; // Leaks an open PostgreSQL transaction!

                return true;
            },
        );

        try {
            (void) $txAfterOwnershipExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected open transaction left by deal ownership callback to fail closed before descriptor fetch.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);

        // 2. Tenant org resolver leaves transaction depth at 1 -> 0 descriptor & 0 Proxyma calls
        $txLevel = 0;
        $txAfterOrgExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:m5tx',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'm5tx-test-hmac-secret-32-bytes-m',
            aifinaTenantOrgResolver: static function () use (&$txLevel): string {
                $txLevel = 1;

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );

        try {
            (void) $txAfterOrgExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected open transaction left by tenant org resolver to fail closed before descriptor fetch.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);

        // 3. Audience-token issuer leaves transaction depth at 1 -> 0 Proxyma calls
        $txLevel = 0;
        $txAfterTokenExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function () use (&$txLevel): string {
                $txLevel = 1;

                return 'sibling_jwt:m5tx';
            },
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'm5tx-test-hmac-secret-32-bytes-m',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );

        try {
            (void) $txAfterTokenExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected open transaction left by audience-token issuer to fail closed before Proxyma invocation.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }
        self::assertSame(0, $proxyCalls);
    }

    #[Test]
    public function r4B1EnforcesVerifiedAccountingEntitlementAndPolicyEpochOnTypedAndDelegatedF01Execution(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $resolvedScope = $this->makeF01Scope(); // licensed ['plan:base', 'app:accounting'], seat ['app:accounting'], policyEpoch = 1
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        $orgResolverCalls = 0;
        $ownershipCalls = 0;
        $descriptorCalls = 0;
        $proxyCalls = 0;

        $executor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r4_b1',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'r4-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$orgResolverCalls): string {
                ++$orgResolverCalls;

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static function () use (&$ownershipCalls): bool {
                ++$ownershipCalls;

                return true;
            },
        );

        $typedQuery = new AifinaFederationGetDealSettlementStatusQuery(
            executor: $executor,
            scopeResolver: static fn (): FlexMcpScopeContext => $resolvedScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );
        $delegatedQuery = new InvokeDelegatedToolQuery(
            executor: $executor,
            scopeResolver: static fn (): FlexMcpScopeContext => $resolvedScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );

        // 1. Verified OperationContext only has plan:base (missing app:accounting) while stale resolved scope still claims app:accounting
        $missingAccountingCtx = new OperationContext(
            accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
            companyMode: 'multi_company',
            visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000030'),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: 'mcp',
        );

        try {
            (void) $typedQuery->execute(
                new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID),
                $missingAccountingCtx,
            );
            self::fail('Expected typed F01 query to reject OperationContext missing app:accounting.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.tariff_required', $problem->errorCode);
        }

        try {
            (void) $delegatedQuery->execute(
                new InvokeDelegatedToolInput(
                    toolName: self::F01_REMOTE_NAME,
                    argumentsJson: '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}',
                ),
                $missingAccountingCtx,
            );
            self::fail('Expected delegated F01 query to reject OperationContext missing app:accounting.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.tariff_required', $problem->errorCode);
        }

        // 2. Verified OperationContext has policyEpoch 2 while stale resolved scope has policyEpoch 1
        $staleEpochCtx = new OperationContext(
            accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
            companyMode: 'multi_company',
            visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 2,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000031'),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: 'mcp',
        );

        try {
            (void) $typedQuery->execute(
                new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID),
                $staleEpochCtx,
            );
            self::fail('Expected typed F01 query to reject resolved scope with mismatched policyEpoch.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('mcp.scope_context_mismatch', $problem->errorCode);
        }

        try {
            (void) $delegatedQuery->execute(
                new InvokeDelegatedToolInput(
                    toolName: self::F01_REMOTE_NAME,
                    argumentsJson: '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}',
                ),
                $staleEpochCtx,
            );
            self::fail('Expected delegated F01 query to reject resolved scope with mismatched policyEpoch.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('mcp.scope_context_mismatch', $problem->errorCode);
        }

        // 3. Resolved scope claiming an unverified extra tariff slot absent from OperationContext is rejected
        $inflatedScope = $this->makeF01Scope(slots: ['plan:base', 'app:accounting', 'app:construction']);
        $matchingCtx = new OperationContext(
            accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
            companyMode: 'multi_company',
            visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000032'),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: 'mcp',
        );

        $inflatedTyped = new AifinaFederationGetDealSettlementStatusQuery(
            executor: $executor,
            scopeResolver: static fn (): FlexMcpScopeContext => $inflatedScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );
        try {
            (void) $inflatedTyped->execute(new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID), $matchingCtx);
            self::fail('Expected inflated scope tariff slots to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('mcp.scope_context_mismatch', $problem->errorCode);
        }

        // 4. Personal AppSeat check remains enforced even when OperationContext + policyEpoch match
        $noSeatScope = $this->makeF01Scope(seats: []);
        $noSeatTyped = new AifinaFederationGetDealSettlementStatusQuery(
            executor: $executor,
            scopeResolver: static fn (): FlexMcpScopeContext => $noSeatScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );
        $noSeatDelegated = new InvokeDelegatedToolQuery(
            executor: $executor,
            scopeResolver: static fn (): FlexMcpScopeContext => $noSeatScope,
            monotonicClock: static fn (): int => 1_000_000_000,
        );

        try {
            (void) $noSeatTyped->execute(new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID), $matchingCtx);
            self::fail('Expected missing personal accounting seat to fail closed on typed query.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.app_seat_required', $problem->errorCode);
        }

        try {
            (void) $noSeatDelegated->execute(
                new InvokeDelegatedToolInput(self::F01_REMOTE_NAME, '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}'),
                $matchingCtx,
            );
            self::fail('Expected missing personal accounting seat to fail closed on delegated query.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.app_seat_required', $problem->errorCode);
        }

        // Zero ownership, descriptor, or Proxyma invocations across ALL negative cases!
        self::assertSame(0, $orgResolverCalls);
        self::assertSame(0, $ownershipCalls);
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);

        // 5. Positive control: matching accounting entitlement, policyEpoch, and personal seat succeed
        $typedOut = $typedQuery->execute(
            new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID),
            $matchingCtx,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $typedOut->canonicalJcsJson);
        $delegatedOut = $delegatedQuery->execute(
            new InvokeDelegatedToolInput(self::F01_REMOTE_NAME, '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}'),
            $matchingCtx,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $delegatedOut->structuredContentJson);
        self::assertSame(2, $proxyCalls);
    }

    #[Test]
    public function r4M2EnforcesAbsoluteDeadlineAcrossPreExecutorDelayLateHttp200AndInitialF01Exhaustion(): void
    {
        $registry = $this->makeRegistry();
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        // 1. Late HTTP 200 Proxyma response (600ms consumed > 500ms budget -> 1600ms >= 1500ms) MUST be rejected as ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $lateProxyExec = new WireOperationMcpExecutor(
            catalog: $this->makeCatalog($registry),
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 600_000_000; // returns HTTP 200 at 1600ms > 1500ms deadline

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:late',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r4-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $lateProxyExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected late HTTP 200 Proxyma response past absolute deadline to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // Exact-boundary expiry (Proxyma returns HTTP 200 at exactly 1500ms == deadline) MUST also be rejected
        $clockNs = 1_000_000_000;
        $exactBoundaryExec = new WireOperationMcpExecutor(
            catalog: $this->makeCatalog($registry),
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 500_000_000; // returns at exact deadline 1500ms

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:boundary',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r4-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $exactBoundaryExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected HTTP 200 Proxyma response at exact deadline expiry to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
        }

        // 2. Completed HTTP 200 before absolute expiry (450ms elapsed, 50ms remaining < 201ms, NOT expired) MUST be accepted!
        $clockNs = 1_000_000_000;
        $withinAbsoluteDeadlineExec = new WireOperationMcpExecutor(
            catalog: $this->makeCatalog($registry),
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 450_000_000; // 50ms remaining (< 201ms), still strictly before 1500ms absolute deadline

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:ontime',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r4-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        $accepted = $withinAbsoluteDeadlineExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 1_500_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, WireOperationMcpExecutor::extractSingleCanonicalText($accepted));

        // 3. Initially exhausted (0ms, -100ms) and sub-minimum (200ms < 201ms) F01 budgets MUST route consistently to ReadOnly -> Unknown
        $descriptorCalls = 0;
        $proxyCalls = 0;
        $ownershipCalls = 0;
        $countingExec = new WireOperationMcpExecutor(
            catalog: $this->makeCatalog($registry),
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:initial',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'r4-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$ownershipCalls): bool {
                ++$ownershipCalls;

                return true;
            },
        );

        foreach ([1_300_000_000, 1_500_000_000, 1_600_000_000] as $nowNs) {
            // Direct executor F01 call (200ms, 0ms, -100ms remaining)
            try {
                (void) $countingExec->execute(
                    scope: $scope,
                    toolName: self::F01_REMOTE_NAME,
                    rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                    deadlineMonotonicNs: 1_500_000_000,
                    nowMonotonicNs: $nowNs,
                );
                self::fail("Expected direct F01 call at now={$nowNs} to fail with ReadOnly -> Unknown.");
            } catch (DomainProblem $problem) {
                self::assertSame(504, $problem->httpStatus());
                self::assertSame(ProblemCategory::Timeout, $problem->category);
                self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
                self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
                self::assertTrue($problem->context['retryable'] ?? false);
            }

            // Meta-tool mcp_invoke_tool targeting F01
            try {
                (void) $countingExec->execute(
                    scope: $scope,
                    toolName: 'mcp_invoke_tool',
                    rawArguments: [
                        'tool_name' => self::F01_REMOTE_NAME,
                        'arguments' => ['dealUuid' => self::GOLDEN_DEAL_UUID],
                    ],
                    deadlineMonotonicNs: 1_500_000_000,
                    nowMonotonicNs: $nowNs,
                );
                self::fail("Expected mcp_invoke_tool F01 call at now={$nowNs} to fail with ReadOnly -> Unknown.");
            } catch (DomainProblem $problem) {
                self::assertSame(504, $problem->httpStatus());
                self::assertSame(ProblemCategory::Timeout, $problem->category);
                self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
                self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
                self::assertTrue($problem->context['retryable'] ?? false);
            }
        }

        // 4. Pre-executor delay inside scopeResolver (600ms consumed before executor entry on 500ms budget) rejects on both typed & delegated queries
        $preDelayClockNs = 1_000_000_000;
        $preDelayCtx = new OperationContext(
            accountId: UuidV7::fromString('01950000-0000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('01950000-0000-7000-8000-000000000002'),
            companyMode: 'multi_company',
            visibleCompanyIds: ['01950000-0000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('01950000-0000-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000004'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000033'),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 1_500_000_000,
            channel: 'mcp',
        );

        $preDelayTyped = new AifinaFederationGetDealSettlementStatusQuery(
            executor: $countingExec,
            scopeResolver: static function () use (&$preDelayClockNs, $scope): FlexMcpScopeContext {
                $preDelayClockNs += 600_000_000; // 600ms pre-executor delay

                return $scope;
            },
            monotonicClock: static function () use (&$preDelayClockNs): int {
                return $preDelayClockNs;
            },
        );
        try {
            (void) $preDelayTyped->execute(new AifinaFederationGetDealSettlementStatusInput(self::GOLDEN_DEAL_UUID), $preDelayCtx);
            self::fail('Expected pre-executor scopeResolver delay exhausting deadline to fail with ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        $preDelayClockNs = 1_000_000_000;
        $preDelayDelegated = new InvokeDelegatedToolQuery(
            executor: $countingExec,
            scopeResolver: static function () use (&$preDelayClockNs, $scope): FlexMcpScopeContext {
                $preDelayClockNs += 600_000_000;

                return $scope;
            },
            monotonicClock: static function () use (&$preDelayClockNs): int {
                return $preDelayClockNs;
            },
        );
        try {
            (void) $preDelayDelegated->execute(
                new InvokeDelegatedToolInput(self::F01_REMOTE_NAME, '{"dealUuid":"'.self::GOLDEN_DEAL_UUID.'"}'),
                $preDelayCtx,
            );
            self::fail('Expected pre-executor scopeResolver delay on delegated F01 query to fail with ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 5. Live scope freshness check consuming 600ms inside executor entry aborts before ownership/descriptor/Proxyma
        $freshClockNs = 1_000_000_000;
        $slowEpochCatalog = $this->makeCatalog(
            $registry,
            liveAuthzEpochReader: static function () use (&$freshClockNs): array {
                $freshClockNs += 600_000_000;

                return ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
            },
        );
        $slowFreshExec = new WireOperationMcpExecutor(
            catalog: $slowEpochCatalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:fresh',
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            proxymaHmacSecret: 'r4-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$ownershipCalls): bool {
                ++$ownershipCalls;

                return true;
            },
            monotonicClockNs: static function () use (&$freshClockNs): int {
                return $freshClockNs;
            },
        );

        try {
            (void) $slowFreshExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected elapsed time in live authz epoch check to abort F01 before ownership/descriptor/Proxyma.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        self::assertSame(0, $ownershipCalls);
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $proxyCalls);
    }

    #[Test]
    public function r5B1RevalidatesAuthoritativeOrgAndDealOwnershipAtStep7BeforeReleasingSettlement(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        // 1. Positive control: stable ownership invokes org resolver twice and ownership checker twice (pre-egress + Step 7)
        $orgResolverCalls = 0;
        $ownershipCalls = 0;
        $proxyCalls = 0;
        $stableExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r5-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function (FlexMcpScopeContext $receivedScope) use (&$orgResolverCalls, $scope): string {
                self::assertSame($scope->companyId, $receivedScope->companyId);
                ++$orgResolverCalls;

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static function (FlexMcpScopeContext $receivedScope, string $dealUuid) use (&$ownershipCalls, $scope): bool {
                self::assertSame($scope->companyId, $receivedScope->companyId);
                self::assertSame(self::GOLDEN_DEAL_UUID, $dealUuid);
                ++$ownershipCalls;

                return true;
            },
        );

        $stableResult = $stableExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, WireOperationMcpExecutor::extractSingleCanonicalText($stableResult));
        self::assertSame(2, $orgResolverCalls);
        self::assertSame(2, $ownershipCalls);
        self::assertSame(1, $proxyCalls);

        // 2. Exact Stage 2 R4 B1 reproduction: deal ownership withdrawn during Proxyma execution -> Step 7 MUST reject (403)
        $dealOwned = true;
        $orgResolverCalls = 0;
        $ownershipCalls = 0;
        $proxyCalls = 0;
        $withdrawnExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$dealOwned, &$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;
                $dealOwned = false; // Ownership revoked while remote call was in flight!

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r5-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$orgResolverCalls): string {
                ++$orgResolverCalls;

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static function () use (&$dealOwned, &$ownershipCalls): bool {
                ++$ownershipCalls;

                return $dealOwned;
            },
        );

        try {
            (void) $withdrawnExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 to reject settlement when deal ownership is withdrawn during remote execution.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame(ProblemCategory::Authorization, $problem->category);
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }
        self::assertSame(2, $orgResolverCalls);
        self::assertSame(2, $ownershipCalls);
        self::assertSame(1, $proxyCalls);

        // 3. Exact Stage 2 R4 B1 reproduction: active company's org binding changed during Proxyma execution -> Step 7 MUST reject (403)
        $boundOrgId = self::GOLDEN_ORG_ID;
        $orgResolverCalls = 0;
        $ownershipCalls = 0;
        $proxyCalls = 0;
        $reboundOrgExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$boundOrgId, &$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;
                $boundOrgId = 'org_01J00000000000000000000099'; // Rebound to another org while remote call was in flight!

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r5-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$boundOrgId, &$orgResolverCalls): string {
                ++$orgResolverCalls;

                return $boundOrgId;
            },
            aifinaDealOwnershipChecker: static function () use (&$ownershipCalls): bool {
                ++$ownershipCalls;

                return true;
            },
        );

        try {
            (void) $reboundOrgExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 to reject settlement when company org binding changes during remote execution.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame(ProblemCategory::Authorization, $problem->category);
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }
        self::assertSame(2, $orgResolverCalls);
        self::assertSame(1, $ownershipCalls);
        self::assertSame(1, $proxyCalls);

        // 4. Org binding becomes null (removed) during Proxyma execution -> Step 7 fails closed (403)
        $nullableOrgId = self::GOLDEN_ORG_ID;
        $unboundOrgExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$nullableOrgId, $validRawResponse): array {
                $nullableOrgId = null;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$nullableOrgId): ?string {
                return $nullableOrgId;
            },
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );

        try {
            (void) $unboundOrgExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 to reject settlement when org binding becomes null during remote execution.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }

        // 5. Ownership checker unavailable during Step 7 within deadline -> fails closed (503) without releasing settlement
        $step7Calls = 0;
        $unavailableStep7Exec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$step7Calls): bool {
                ++$step7Calls;
                if ($step7Calls === 2) {
                    throw new RuntimeException('CRM ownership replica unavailable');
                }

                return true;
            },
        );

        try {
            (void) $unavailableStep7Exec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 ownership dependency failure to fail closed with 503.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame(ProblemCategory::Unavailable, $problem->category);
            self::assertSame('aifina.f01_ownership_verification_unavailable', $problem->errorCode);
        }

        // 6. Step 7 ownership recheck leaks an open DB transaction (S04) -> fails closed with mcp.tx0_boundary_violation
        $txLevel = 0;
        $step7TxCalls = 0;
        $txLeakStep7Exec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'r5-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$txLevel, &$step7TxCalls): bool {
                ++$step7TxCalls;
                if ($step7TxCalls === 2) {
                    $txLevel = 1;
                }

                return true;
            },
        );

        try {
            (void) $txLeakStep7Exec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 open transaction leak to fail closed with mcp.tx0_boundary_violation.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }

        // 7. Step 7 ownership recheck exhausts remaining deadline past absolute expiry (S03) -> ReadOnly -> Unknown (504)
        $clockNs = 1_000_000_000;
        $step7SlowCalls = 0;
        $slowStep7Exec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 400_000_000; // 100ms remaining before Step 7

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$clockNs, &$step7SlowCalls): bool {
                ++$step7SlowCalls;
                if ($step7SlowCalls === 2) {
                    $clockNs += 150_000_000; // 550ms total > 500ms absolute deadline
                }

                return true;
            },
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $slowStep7Exec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 deadline expiry to fail closed with ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
    }

    #[Test]
    public function r5M2NormalizesAllF01TimeoutPathsWhilePreservingGenuineNonTimeoutErrors(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        // 1. M2.A exact reproduction: descriptor returns null after 600ms on 500ms budget -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $proxyCalls = 0;
        $lateNullDescriptorExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static function () use (&$clockNs): ?string {
                $clockNs += 600_000_000; // Exceeds 500ms deadline and returns null

                return null;
            },
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $lateNullDescriptorExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected late null descriptor past deadline to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $proxyCalls);

        // 1b. Non-timeout control: descriptor returns null at 100ms (deadline valid) -> preserved as 503 ai.aifina_descriptor_unavailable
        $clockNs = 1_000_000_000;
        $timelyNullDescriptorExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static function () use (&$clockNs): ?string {
                $clockNs += 100_000_000; // Within 500ms deadline

                return null;
            },
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $timelyNullDescriptorExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected genuine null descriptor within deadline to remain 503 ai.aifina_descriptor_unavailable.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame(ProblemCategory::Unavailable, $problem->category);
            self::assertSame('ai.aifina_descriptor_unavailable', $problem->errorCode);
        }

        // 2. M2.B exact reproduction: audience-token issuer throws typed ProblemCategory::Timeout -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $tokenTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function (): string {
                throw new DomainProblem(
                    category: ProblemCategory::Timeout,
                    errorCode: 'wire.deadline_exceeded',
                    detail: 'RFC 8707 STS token endpoint timed out.',
                    httpStatusOverride: 504,
                );
            },
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $tokenTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected typed Timeout from audience-token issuer to normalize to ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $proxyCalls);

        // 2b. Audience-token issuer returns empty string after 600ms -> 504 ReadOnly -> Unknown; at 100ms -> preserved as 401
        $clockNs = 1_000_000_000;
        $lateEmptyTokenExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static function () use (&$clockNs): string {
                $clockNs += 600_000_000;

                return '';
            },
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $lateEmptyTokenExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected empty audience token after deadline expiry to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        $clockNs = 1_000_000_000;
        $timelyEmptyTokenExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static function () use (&$clockNs): string {
                $clockNs += 100_000_000;

                return '';
            },
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $timelyEmptyTokenExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected genuine empty audience token within deadline to remain 401.');
        } catch (DomainProblem $problem) {
            self::assertSame(401, $problem->httpStatus());
            self::assertSame('ai.aifina_audience_token_failed', $problem->errorCode);
        }

        // 2c. Other F01 preparation callbacks (HMAC signer, org resolver) throwing typed Timeout -> 504 ReadOnly -> Unknown
        $hmacTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSigner: static function (): string {
                throw new DomainProblem(
                    category: ProblemCategory::Timeout,
                    errorCode: 'kms.sign_timeout',
                    detail: 'KMS HMAC signing timed out.',
                    httpStatusOverride: 504,
                );
            },
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $hmacTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected HMAC signer typed Timeout to normalize to ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        $orgTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function (): ?string {
                throw new DomainProblem(
                    category: ProblemCategory::Timeout,
                    errorCode: 'wire.deadline_exceeded',
                    detail: 'Org resolver timed out.',
                    httpStatusOverride: 504,
                );
            },
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $orgTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected org resolver typed Timeout to normalize to ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 3. M2.C exact reproduction: Proxyma throws "deadline exceeded" after 600ms -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $proxyDeadlineExceededLateExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs): array {
                $clockNs += 600_000_000;

                throw new RuntimeException('gRPC transport error: deadline exceeded');
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );

        try {
            (void) $proxyDeadlineExceededLateExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Proxyma "deadline exceeded" after 600ms to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 3b. Proxyma throws non-timeout transport message AFTER 600ms (past absolute deadline) -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $proxyLateTransportErrorExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs): array {
                $clockNs += 600_000_000;

                throw new RuntimeException('Upstream socket closed unexpectedly');
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $proxyLateTransportErrorExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Proxyma transport error after deadline expiry to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 3c. Proxyma throws "deadline exceeded" BEFORE local deadline (at 100ms) -> still 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $proxyEarlyDeadlineExceededExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs): array {
                $clockNs += 100_000_000;

                throw new RuntimeException('Upstream reported deadline exceeded');
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $proxyEarlyDeadlineExceededExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected remote "deadline exceeded" message to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 3d. Genuine non-timeout transport failure at 100ms (deadline valid) -> preserved as 502 aifina.f01_upstream_transport_error
        $clockNs = 1_000_000_000;
        $proxyGenuineTransportErrExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs): array {
                $clockNs += 100_000_000;

                throw new RuntimeException('TLS handshake refused by peer');
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $proxyGenuineTransportErrExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected genuine non-timeout transport error within deadline to remain 502.');
        } catch (DomainProblem $problem) {
            self::assertSame(502, $problem->httpStatus());
            self::assertSame(ProblemCategory::Unavailable, $problem->category);
            self::assertSame('aifina.f01_upstream_transport_error', $problem->errorCode);
        }

        // 3e. Descriptor exception after 600ms -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $descriptorLateErrExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static function () use (&$clockNs): string {
                $clockNs += 600_000_000;

                throw new RuntimeException('Descriptor upstream connection reset');
            },
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $descriptorLateErrExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected descriptor exception after deadline expiry to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 3f. Genuine non-timeout DomainProblem from Proxyma at 100ms -> preserved untouched
        $clockNs = 1_000_000_000;
        $proxyGenuine403Exec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs): array {
                $clockNs += 100_000_000;

                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'aifina.f01_forbidden',
                    detail: 'aiFina denied access.',
                    httpStatusOverride: 403,
                );
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r5_m2',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r5-m2-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $proxyGenuine403Exec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected genuine non-timeout 403 DomainProblem within deadline to remain 403.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame(ProblemCategory::Authorization, $problem->category);
            self::assertSame('aifina.f01_forbidden', $problem->errorCode);
        }
    }

    #[Test]
    public function r6B1RevalidatesLiveCallerScopeBeforeProxymaAndBeforeSettlementRelease(): void
    {
        $registry = $this->makeRegistry();
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        // 1. Positive control: stable accounting entitlement and epochs succeed and consult live readers 3 times
        //    (executor entry, post-descriptor/pre-token, and post-Step-7/pre-release).
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $liveSnapshot = [
            'snapshot_id' => 'snap_aifina_f01',
            'user_app_seats' => [$scope->actorId => ['app:accounting']],
        ];
        $epochReads = 0;
        $entitlementReads = 0;
        $tokenCalls = 0;
        $proxyCalls = 0;
        $catalog = $this->makeCatalog(
            $registry,
            liveAuthzEpochReader: static function () use (&$liveEpochs, &$epochReads): array {
                ++$epochReads;

                return $liveEpochs;
            },
            liveEntitlementReader: static function () use (&$liveSnapshot, &$entitlementReads): array {
                ++$entitlementReads;

                return $liveSnapshot;
            },
        );
        $stableExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function () use (&$tokenCalls): string {
                ++$tokenCalls;

                return 'sibling_jwt:r6_b1';
            },
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r6-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );

        $stableResult = $stableExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, WireOperationMcpExecutor::extractSingleCanonicalText($stableResult));
        self::assertSame(1, $tokenCalls);
        self::assertSame(1, $proxyCalls);
        self::assertSame(3, $epochReads);
        self::assertSame(3, $entitlementReads);

        // 2. Revoked before executor entry -> 409 mcp.scope_epoch_stale, 0 descriptor/token/Proxyma calls
        $liveEpochs = ['pol' => 2, 'rev' => 1, 'rol' => 1, 'seat' => 2];
        $liveSnapshot = [
            'snapshot_id' => 'snap_aifina_f01',
            'user_app_seats' => [$scope->actorId => []],
        ];
        $descriptorCalls = 0;
        $tokenCalls = 0;
        $proxyCalls = 0;
        $entryRevokedExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function () use (&$tokenCalls): string {
                ++$tokenCalls;

                return 'sibling_jwt:r6_b1';
            },
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, $validLiveDescriptor): string {
                ++$descriptorCalls;

                return $validLiveDescriptor;
            },
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r6-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $entryRevokedExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected pre-entry accounting seat revocation to reject with 409 mcp.scope_epoch_stale.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame(ProblemCategory::Conflict, $problem->category);
            self::assertSame('mcp.scope_epoch_stale', $problem->errorCode);
        }
        self::assertSame(0, $descriptorCalls);
        self::assertSame(0, $tokenCalls);
        self::assertSame(0, $proxyCalls);

        // 3. Exact Stage 2 R5 B1 reproduction: accounting seat revoked during descriptor acquisition
        //    (org binding and deal ownership remain valid) -> MUST prevent token issuance and Proxyma invocation!
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $liveSnapshot = [
            'snapshot_id' => 'snap_aifina_f01',
            'user_app_seats' => [$scope->actorId => ['app:accounting']],
        ];
        $epochReads = 0;
        $entitlementReads = 0;
        $descriptorCalls = 0;
        $tokenCalls = 0;
        $proxyCalls = 0;
        $revokedDuringDescriptorExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function () use (&$tokenCalls): string {
                ++$tokenCalls;

                return 'sibling_jwt:r6_b1';
            },
            liveAifinaSchemaProvider: static function () use (&$descriptorCalls, &$liveEpochs, &$liveSnapshot, $scope, $validLiveDescriptor): string {
                ++$descriptorCalls;
                $liveEpochs = ['pol' => 2, 'rev' => 1, 'rol' => 1, 'seat' => 2];
                $liveSnapshot = [
                    'snapshot_id' => 'snap_aifina_f01',
                    'user_app_seats' => [$scope->actorId => []],
                ];

                return $validLiveDescriptor;
            },
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r6-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $revokedDuringDescriptorExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected accounting seat revocation during descriptor acquisition to block Proxyma with 409 mcp.scope_epoch_stale.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame(ProblemCategory::Conflict, $problem->category);
            self::assertSame('mcp.scope_epoch_stale', $problem->errorCode);
        }
        self::assertSame(1, $descriptorCalls);
        self::assertSame(0, $tokenCalls);
        self::assertSame(0, $proxyCalls);
        self::assertSame(2, $epochReads);
        self::assertSame(2, $entitlementReads);

        // 4. Exact Stage 2 R5 B1 reproduction: accounting seat revoked during Proxyma execution
        //    (org binding and deal ownership remain valid) -> MUST reject with 409 and NEVER release settlement!
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $liveSnapshot = [
            'snapshot_id' => 'snap_aifina_f01',
            'user_app_seats' => [$scope->actorId => ['app:accounting']],
        ];
        $epochReads = 0;
        $entitlementReads = 0;
        $proxyCalls = 0;
        $revokedDuringProxyExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, &$liveEpochs, &$liveSnapshot, $scope, $validRawResponse): array {
                ++$proxyCalls;
                $liveEpochs = ['pol' => 2, 'rev' => 1, 'rol' => 1, 'seat' => 2];
                $liveSnapshot = [
                    'snapshot_id' => 'snap_aifina_f01',
                    'user_app_seats' => [$scope->actorId => []],
                ];

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r6-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $revokedDuringProxyExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected accounting seat revocation during Proxyma execution to prevent settlement release with 409 mcp.scope_epoch_stale.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame(ProblemCategory::Conflict, $problem->category);
            self::assertSame('mcp.scope_epoch_stale', $problem->errorCode);
        }
        self::assertSame(1, $proxyCalls);
        self::assertSame(3, $epochReads);
        self::assertSame(3, $entitlementReads);

        // 5. Entitlement-only seat removal (without epoch increment) during Proxyma execution -> 409 mcp.scope_epoch_stale
        $liveEpochs = ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
        $liveSnapshot = [
            'snapshot_id' => 'snap_aifina_f01',
            'user_app_seats' => [$scope->actorId => ['app:accounting']],
        ];
        $entitlementOnlyRevokedExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$liveSnapshot, $scope, $validRawResponse): array {
                $liveSnapshot = [
                    'snapshot_id' => 'snap_aifina_f01',
                    'user_app_seats' => [$scope->actorId => []],
                ];

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static fn (): int => 0,
            proxymaHmacSecret: 'r6-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $entitlementOnlyRevokedExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected live entitlement snapshot seat removal during remote call to reject with 409 mcp.scope_epoch_stale.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame(ProblemCategory::Conflict, $problem->category);
            self::assertSame('mcp.scope_epoch_stale', $problem->errorCode);
        }

        // 6a. Post-Step-7 live scope recheck leaking an open DB transaction (S04) -> 500 mcp.tx0_boundary_violation
        $txLevel = 0;
        $txEpochCalls = 0;
        $txCatalog = $this->makeCatalog(
            $registry,
            liveAuthzEpochReader: static function () use (&$txLevel, &$txEpochCalls): array {
                ++$txEpochCalls;
                if ($txEpochCalls === 3) {
                    $txLevel = 1;
                }

                return ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
            },
        );
        $txLeakPostScopeExec = new WireOperationMcpExecutor(
            catalog: $txCatalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'r6-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $txLeakPostScopeExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected post-Step-7 live scope recheck transaction leak to fail closed with mcp.tx0_boundary_violation.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }

        // 6b. Post-Step-7 live scope recheck exhausting absolute deadline (S03) -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $slowScopeCalls = 0;
        $slowScopeCatalog = $this->makeCatalog(
            $registry,
            liveAuthzEpochReader: static function () use (&$clockNs, &$slowScopeCalls): array {
                ++$slowScopeCalls;
                if ($slowScopeCalls === 3) {
                    $clockNs += 150_000_000; // 400ms + 150ms = 550ms > 500ms deadline
                }

                return ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1];
            },
        );
        $slowPostScopeExec = new WireOperationMcpExecutor(
            catalog: $slowScopeCatalog,
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 400_000_000;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_b1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-b1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $slowPostScopeExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected post-Step-7 live scope recheck deadline expiry to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
    }

    #[Test]
    public function r6M1CompletesF01TimeoutNormalizationForLateNegativeDecisionsWrappedTimeoutsAndTaintEvaluator(): void
    {
        $registry = $this->makeRegistry();
        $catalog = $this->makeCatalog($registry);
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        // 1. Pre-egress ownership returns false at 550ms (past 500ms deadline) -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $proxyCalls = 0;
        $preEgressLateFalseExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$clockNs): bool {
                $clockNs += 550_000_000;

                return false;
            },
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $preEgressLateFalseExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected pre-egress ownership returning false past deadline to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $proxyCalls);

        // 2. Step 7 ownership returns false at 550ms (past 500ms deadline) -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $ownershipCalls = 0;
        $step7LateFalseExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 400_000_000;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$clockNs, &$ownershipCalls): bool {
                ++$ownershipCalls;
                if ($ownershipCalls === 2) {
                    $clockNs += 150_000_000; // 550ms total > 500ms deadline

                    return false;
                }

                return true;
            },
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $step7LateFalseExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 ownership returning false past deadline to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 3. Step 7 organization changes to another org at 550ms (past 500ms deadline) -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $orgCalls = 0;
        $step7LateOrgChangeExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 400_000_000;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$clockNs, &$orgCalls): string {
                ++$orgCalls;
                if ($orgCalls === 2) {
                    $clockNs += 150_000_000; // 550ms total > 500ms deadline

                    return 'org_01J00000000000000000000099';
                }

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $step7LateOrgChangeExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 changed org past deadline to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 4a. Proxyma wraps typed ProblemCategory::Timeout inside ProblemCategory::Unavailable -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $proxyWrappedTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs): array {
                $clockNs += 100_000_000;

                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'proxyma.unavailable',
                    detail: 'Proxyma sibling hop unavailable.',
                    httpStatusOverride: 503,
                    previous: new DomainProblem(
                        category: ProblemCategory::Timeout,
                        errorCode: 'wire.deadline_exceeded',
                        detail: 'Upstream aiFina read timed out.',
                        httpStatusOverride: 504,
                    ),
                );
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $proxyWrappedTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Proxyma Unavailable wrapping typed Timeout to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 4b. Descriptor provider and preparation callback wrapping typed Timeout inside Unavailable -> 504 ReadOnly -> Unknown
        $descriptorWrappedTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static function (): string {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'proxyma.unavailable',
                    detail: 'Descriptor fetch unavailable.',
                    httpStatusOverride: 503,
                    previous: new DomainProblem(
                        category: ProblemCategory::Timeout,
                        errorCode: 'wire.deadline_exceeded',
                        detail: 'Descriptor fetch timed out.',
                        httpStatusOverride: 504,
                    ),
                );
            },
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $descriptorWrappedTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected descriptor Unavailable wrapping typed Timeout to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $proxyCalls);

        $tokenWrappedTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static function (): string {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'sts.unavailable',
                    detail: 'STS unavailable.',
                    httpStatusOverride: 503,
                    previous: new DomainProblem(
                        category: ProblemCategory::Timeout,
                        errorCode: 'wire.deadline_exceeded',
                        detail: 'STS token exchange timed out.',
                        httpStatusOverride: 504,
                    ),
                );
            },
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $tokenWrappedTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected token issuer Unavailable wrapping typed Timeout to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }

        // 4c. Control: Genuine non-timeout Unavailable from Proxyma within deadline remains 503 proxyma.unavailable
        $clockNs = 1_000_000_000;
        $proxyGenuineUnavailableExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs): array {
                $clockNs += 100_000_000;

                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'proxyma.unavailable',
                    detail: 'Proxyma circuit breaker open.',
                    httpStatusOverride: 503,
                    previous: new RuntimeException('TLS handshake refused'),
                );
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $proxyGenuineUnavailableExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected genuine non-timeout Unavailable within deadline to remain 503 proxyma.unavailable.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame(ProblemCategory::Unavailable, $problem->category);
            self::assertSame('proxyma.unavailable', $problem->errorCode);
        }

        // 5a. Configured taintPolicyEvaluator throws typed Timeout -> 504 ReadOnly -> Unknown
        $taintTimeoutExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            taintPolicyEvaluator: static function (): array {
                throw new DomainProblem(
                    category: ProblemCategory::Timeout,
                    errorCode: 'wire.deadline_exceeded',
                    detail: 'Taint policy evaluator timed out.',
                    httpStatusOverride: 504,
                );
            },
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $taintTimeoutExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected taint evaluator typed Timeout to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $proxyCalls);

        // 5b. Configured taintPolicyEvaluator exceeds deadline while returning normally -> 504 ReadOnly -> Unknown
        $clockNs = 1_000_000_000;
        $taintSlowExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            taintPolicyEvaluator: static function () use (&$clockNs): array {
                $clockNs += 550_000_000;

                return [
                    'taint_escalated' => false,
                    'requires_confirmation_gate' => false,
                    'requires_explicit_taint_ack' => false,
                ];
            },
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $taintSlowExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected slow taint evaluator past deadline to classify as ReadOnly -> Unknown.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame(ProblemCategory::Timeout, $problem->category);
            self::assertSame('aifina.f01_readonly_timeout_unknown', $problem->errorCode);
            self::assertSame('ReadOnly -> Unknown', $problem->context['outcome_classification'] ?? null);
            self::assertTrue($problem->context['retryable'] ?? false);
        }
        self::assertSame(0, $proxyCalls);

        // 6. Within-deadline authorization controls retained: pre-egress false, Step 7 false, Step 7 org change -> 403
        $clockNs = 1_000_000_000;
        $timelyPreEgressDeniedExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$clockNs): bool {
                $clockNs += 100_000_000;

                return false;
            },
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $timelyPreEgressDeniedExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected pre-egress ownership denial within deadline to remain 403.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame(ProblemCategory::Authorization, $problem->category);
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }

        $clockNs = 1_000_000_000;
        $timelyStep7Calls = 0;
        $timelyStep7DeniedExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 100_000_000;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$clockNs, &$timelyStep7Calls): bool {
                ++$timelyStep7Calls;
                if ($timelyStep7Calls === 2) {
                    $clockNs += 100_000_000;

                    return false;
                }

                return true;
            },
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $timelyStep7DeniedExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 ownership denial within deadline to remain 403.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame(ProblemCategory::Authorization, $problem->category);
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }

        $clockNs = 1_000_000_000;
        $timelyStep7OrgCalls = 0;
        $timelyStep7OrgChangeExec = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$clockNs, $validRawResponse): array {
                $clockNs += 100_000_000;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r6_m1',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            proxymaHmacSecret: 'r6-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$clockNs, &$timelyStep7OrgCalls): string {
                ++$timelyStep7OrgCalls;
                if ($timelyStep7OrgCalls === 2) {
                    $clockNs += 100_000_000;

                    return 'org_01J00000000000000000000099';
                }

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static fn (): bool => true,
            monotonicClockNs: static function () use (&$clockNs): int {
                return $clockNs;
            },
        );
        try {
            (void) $timelyStep7OrgChangeExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 1_500_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 org change within deadline to remain 403.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame(ProblemCategory::Authorization, $problem->category);
            self::assertSame('aifina.f01_deal_tenant_mismatch', $problem->errorCode);
        }
    }

    #[Test]
    public function r7M1AssertsZeroTransactionDepthBeforePostDescriptorAndPostStep7LiveScopeReaders(): void
    {
        $registry = $this->makeRegistry();
        $scope = $this->makeF01Scope();
        $validLiveDescriptor = $this->makeValidP07LiveF01DescriptorJson();
        $validRawResponse = $this->makeGoldenValidRawResponse(wrapJsonRpc: true);

        $makeInstrumentedCatalog = function (
            int &$txLevel,
            array &$epochReaderDepths,
            array &$entitlementReaderDepths,
            bool &$revoked,
        ) use ($registry, $scope): DynamicToolsetCatalog {
            return $this->makeCatalog(
                $registry,
                liveAuthzEpochReader: static function () use (&$txLevel, &$epochReaderDepths, &$revoked): array {
                    $epochReaderDepths[] = $txLevel;

                    return [
                        'pol' => 1,
                        'rev' => $revoked ? 2 : 1,
                        'rol' => 1,
                        'seat' => $revoked ? 2 : 1,
                    ];
                },
                liveEntitlementReader: static function () use (&$txLevel, &$entitlementReaderDepths, &$revoked, $scope): array {
                    $entitlementReaderDepths[] = $txLevel;

                    return [
                        'tariff_slots' => ['plan:base', 'app:accounting'],
                        'tariff_features' => ['ai.mcp.enabled', 'aifina.core.enabled'],
                        'user_app_seats' => [$scope->actorId => $revoked ? [] : ['app:accounting']],
                    ];
                },
            );
        };

        // 1. Stable control: all 3 live authz + entitlement reader invocations occur at txLevel === 0
        $txLevel = 0;
        $epochDepths = [];
        $entitlementDepths = [];
        $revoked = false;
        $controlExec = new WireOperationMcpExecutor(
            catalog: $makeInstrumentedCatalog($txLevel, $epochDepths, $entitlementDepths, $revoked),
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r7_m1_ctrl',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'r7-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        $controlResult = $controlExec->execute(
            scope: $scope,
            toolName: self::F01_REMOTE_NAME,
            rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
            deadlineMonotonicNs: 5_000_000_000,
            nowMonotonicNs: 1_000_000_000,
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $controlResult['content'][0]['text'] ?? null);
        self::assertSame([0, 0, 0], $epochDepths);
        self::assertSame([0, 0, 0], $entitlementDepths);

        // 2. Descriptor provider leaves DB transaction open -> 500 mcp.tx0_boundary_violation BEFORE 2nd reader call
        $txLevel = 0;
        $epochDepths = [];
        $entitlementDepths = [];
        $revoked = false;
        $tokenIssued = 0;
        $proxyCalls = 0;
        $descriptorLeakExec = new WireOperationMcpExecutor(
            catalog: $makeInstrumentedCatalog($txLevel, $epochDepths, $entitlementDepths, $revoked),
            proxymaAifinaInvoker: static function () use (&$proxyCalls, $validRawResponse): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => $validRawResponse];
            },
            rfc8707AudienceTokenIssuer: static function () use (&$tokenIssued): string {
                ++$tokenIssued;

                return 'sibling_jwt:r7_m1_desc_leak';
            },
            liveAifinaSchemaProvider: static function () use (&$txLevel, $validLiveDescriptor): string {
                $txLevel = 1;

                return $validLiveDescriptor;
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'r7-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $descriptorLeakExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected descriptor-provider open transaction to fail closed before post-descriptor live scope readers.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame(ProblemCategory::Internal, $problem->category);
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }
        self::assertSame([0], $epochDepths, 'Live authz epoch reader must never execute at nonzero transaction depth.');
        self::assertSame([0], $entitlementDepths, 'Live entitlement reader must never execute at nonzero transaction depth.');
        self::assertSame(0, $tokenIssued);
        self::assertSame(0, $proxyCalls);

        // 3. Step 7 ownership checker leaves DB transaction open -> 500 mcp.tx0_boundary_violation BEFORE 3rd reader call
        $txLevel = 0;
        $epochDepths = [];
        $entitlementDepths = [];
        $revoked = false;
        $ownershipCalls = 0;
        $step7LeakExec = new WireOperationMcpExecutor(
            catalog: $makeInstrumentedCatalog($txLevel, $epochDepths, $entitlementDepths, $revoked),
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r7_m1_step7_leak',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'r7-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$txLevel, &$ownershipCalls): bool {
                ++$ownershipCalls;
                if ($ownershipCalls === 2) {
                    $txLevel = 1;
                }

                return true;
            },
        );
        try {
            (void) $step7LeakExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 ownership checker open transaction to fail closed before post-Step-7 live scope readers.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame(ProblemCategory::Internal, $problem->category);
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }
        self::assertSame([0, 0], $epochDepths, 'Live authz epoch reader must never execute at nonzero transaction depth after Step 7.');
        self::assertSame([0, 0], $entitlementDepths, 'Live entitlement reader must never execute at nonzero transaction depth after Step 7.');

        // 4. Step 7 ownership checker leaves DB transaction open AND entitlement is revoked ->
        //    must still fail with 500 mcp.tx0_boundary_violation BEFORE calling live readers (never 409 after depth-1 Redis I/O)
        $txLevel = 0;
        $epochDepths = [];
        $entitlementDepths = [];
        $revoked = false;
        $ownershipCalls = 0;
        $step7LeakWithRevocationExec = new WireOperationMcpExecutor(
            catalog: $makeInstrumentedCatalog($txLevel, $epochDepths, $entitlementDepths, $revoked),
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r7_m1_step7_leak_revoked',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'r7-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
            aifinaDealOwnershipChecker: static function () use (&$txLevel, &$revoked, &$ownershipCalls): bool {
                ++$ownershipCalls;
                if ($ownershipCalls === 2) {
                    $txLevel = 1;
                    $revoked = true;
                }

                return true;
            },
        );
        try {
            (void) $step7LeakWithRevocationExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 transaction leak with concurrent revocation to fail closed with 500 before live scope readers.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame(ProblemCategory::Internal, $problem->category);
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }
        self::assertSame([0, 0], $epochDepths, 'Concurrent revocation must not invoke live authz reader at nonzero transaction depth.');
        self::assertSame([0, 0], $entitlementDepths, 'Concurrent revocation must not invoke live entitlement reader at nonzero transaction depth.');

        // 5. Step 7 tenant org resolver leaves DB transaction open -> 500 mcp.tx0_boundary_violation BEFORE 3rd reader call
        $txLevel = 0;
        $epochDepths = [];
        $entitlementDepths = [];
        $revoked = false;
        $orgResolverCalls = 0;
        $step7OrgLeakExec = new WireOperationMcpExecutor(
            catalog: $makeInstrumentedCatalog($txLevel, $epochDepths, $entitlementDepths, $revoked),
            proxymaAifinaInvoker: static fn (): array => ['http_status' => 200, 'raw_body' => $validRawResponse],
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:r7_m1_step7_org_leak',
            liveAifinaSchemaProvider: static fn (): string => $validLiveDescriptor,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            proxymaHmacSecret: 'r7-m1-test-hmac-secret-32-bytes-min',
            aifinaTenantOrgResolver: static function () use (&$txLevel, &$orgResolverCalls): string {
                ++$orgResolverCalls;
                if ($orgResolverCalls === 2) {
                    $txLevel = 1;
                }

                return self::GOLDEN_ORG_ID;
            },
            aifinaDealOwnershipChecker: static fn (): bool => true,
        );
        try {
            (void) $step7OrgLeakExec->execute(
                scope: $scope,
                toolName: self::F01_REMOTE_NAME,
                rawArguments: ['dealUuid' => self::GOLDEN_DEAL_UUID],
                deadlineMonotonicNs: 5_000_000_000,
                nowMonotonicNs: 1_000_000_000,
            );
            self::fail('Expected Step 7 org resolver open transaction to fail closed before post-Step-7 live scope readers.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame(ProblemCategory::Internal, $problem->category);
            self::assertSame('mcp.tx0_boundary_violation', $problem->errorCode);
        }
        self::assertSame([0, 0], $epochDepths, 'Live authz reader must never execute after Step 7 org resolver leaks a transaction.');
        self::assertSame([0, 0], $entitlementDepths, 'Live entitlement reader must never execute after Step 7 org resolver leaks a transaction.');
    }

    private function makeValidP07LiveF01DescriptorJson(): string
    {
        $schemaPath = dirname(__DIR__, 5).'/apps/ai/config/federation/schemas/f01-deal-settlement.v1.schema.json';
        $outputSchema = json_decode((string) file_get_contents($schemaPath), false, 64, JSON_THROW_ON_ERROR);

        $descriptor = (object) [
            '_meta' => (object) [
                'ability' => 'treasury.calendar.read',
                'ai_forbidden' => false,
                'annotations' => (object) [
                    'destructiveHint' => false,
                    'idempotentHint' => true,
                    'openWorldHint' => false,
                    'readOnlyHint' => true,
                ],
                'com.axioma/schemaPin' => self::EXPECTED_FULL_PIN,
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
            'name' => self::F01_REMOTE_NAME,
            'outputSchema' => $outputSchema,
            'x-provenance' => 'S03.04',
        ];

        return (new JcsCanonicalizer())->canonicalizeValue($descriptor, false);
    }

    private function makeGoldenValidRawResponse(bool $wrapJsonRpc): string
    {
        $result = (object) [
            'structuredContent' => json_decode(self::GOLDEN_CANONICAL_TEXT, false, 64, JSON_THROW_ON_ERROR),
            'content' => [
                (object) [
                    'type' => 'text',
                    'text' => self::GOLDEN_CANONICAL_TEXT,
                ],
            ],
            'isError' => false,
        ];

        $payload = $wrapJsonRpc
            ? (object) ['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]
            : $result;

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function makeCanonicalJson(): CanonicalJson
    {
        return new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };
    }

    private function makeRegistry(): CanonicalToolRegistry
    {
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $this->makeCanonicalJson());
        $registry->registerCanonicalAiAndAifinaTools();

        return $registry;
    }

    /**
     * @param ?\Closure(string, string): array{pol: int, rev: int, rol: int, seat: int} $liveAuthzEpochReader
     * @param ?\Closure(string): ?array<string, mixed> $liveEntitlementReader
     */
    private function makeCatalog(
        CanonicalToolRegistry $registry,
        ?\Closure $liveAuthzEpochReader = null,
        ?\Closure $liveEntitlementReader = null,
    ): DynamicToolsetCatalog {
        if (class_exists(\KnowKit\ContextCompilers\Compiler\PromptCacheCompiler::class)) {
            return new DynamicToolsetCatalog(
                $registry,
                liveAuthzEpochReader: $liveAuthzEpochReader,
                liveEntitlementReader: $liveEntitlementReader,
            );
        }

        // Pure unit fallback when running outside apps/ai vendor autoload (isolated worktree)
        $ref = new ReflectionClass(DynamicToolsetCatalog::class);
        /** @var DynamicToolsetCatalog $catalog */
        $catalog = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('registry')->setValue($catalog, $registry);
        $ref->getProperty('liveAuthzEpochReader')->setValue($catalog, $liveAuthzEpochReader);
        $ref->getProperty('liveEntitlementReader')->setValue($catalog, $liveEntitlementReader);
        $ref->getProperty('mcpNotificationSink')->setValue($catalog, null);

        return $catalog;
    }

    /**
     * @param list<string> $slots
     * @param list<string> $seats
     */
    private function makeF01Scope(
        array $slots = ['plan:base', 'app:accounting'],
        array $seats = ['app:accounting'],
    ): FlexMcpScopeContext {
        $accountId = '01950000-0000-7000-8000-000000000001';
        $companyId = '01950000-0000-7000-8000-000000000002';
        $actorId = '01950000-0000-7000-8000-000000000003';
        $roleId = '01950000-0000-7000-8000-000000000004';

        $hash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            userAppSeats: $seats,
            tariffSnapshotId: 'snap_aifina_f01',
            policyEpoch: 1,
            roleEpoch: 1,
            appSeatEpoch: 1,
        );

        return new FlexMcpScopeContext(
            accountId: $accountId,
            tenantDbName: 'acc_0195000000007000',
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            accountTariffSlots: $slots,
            accountTariffFeatures: ['ai.mcp.enabled', 'aifina.core.enabled'],
            userAppSeats: $seats,
            activeRoleCapabilities: ['ai.mcp.discover', 'treasury.calendar.read'],
            agentAllowlist: null,
            revocationEpoch: 1,
            policyEpoch: 1,
            roleEpoch: 1,
            appSeatEpoch: 1,
            tariffSnapshotId: 'snap_aifina_f01',
            hostScopeHash: $hash,
            authTransport: 'ed25519_assertion',
        );
    }
}
