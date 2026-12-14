<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests\Unit;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\AifinaFederationResponseVerifier;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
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
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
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
    '/modules/ai/McpHub/src/Application/Services/WireOperationMcpExecutor.php',
] as $relPath) {
    if (is_file($repoRoot.$relPath)) {
        require_once $repoRoot.$relPath;
    }
}

final class AifinaF01StrictVerificationTest extends TestCase
{
    private const string F01_REMOTE_NAME = 'aifina_federation_get_deal_settlement_status';
    private const string F01_LOGICAL_NAME = 'aifina.federation.get_deal_settlement_status';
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
        $forgedPin = $verifier->computeFullDescriptorPin($tampered);
        $tampered->_meta->{'com.axioma/schemaPin'} = $forgedPin;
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
            $verifier->verifyLiveDescriptorAgainstLock(self::F01_REMOTE_NAME, $tampered);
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

        try {
            $verifier->verifyLiveDescriptorAgainstLock(self::F01_REMOTE_NAME, $metaTampered);
            self::fail('Expected _meta tampering to be rejected by fullDescriptorSha256.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('ai.federated_tool_schema_tampered', $problem->errorCode);
        }

        /** @var stdClass $missingOutputSchema */
        $missingOutputSchema = json_decode($this->makeValidP07LiveF01DescriptorJson(), false, 64, JSON_THROW_ON_ERROR);
        unset($missingOutputSchema->outputSchema);

        try {
            $verifier->verifyLiveDescriptorAgainstLock(self::F01_REMOTE_NAME, $missingOutputSchema);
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
        self::assertSame(self::F01_LOGICAL_NAME, $f01['x-flexcrm-logical-tool']);
        self::assertSame('app:accounting', $f01['required_tariff_slot']);
        self::assertSame('app:accounting', $f01['required_app_seat']);
        self::assertSame(['treasury.calendar.read'], $f01['required_permissions']);
        self::assertSame(['dealUuid'], $f01['input_schema']['required']);
        self::assertArrayNotHasKey('counterparty_ref', $f01['input_schema']['properties']);
        self::assertStringStartsWith('d80c0127a5db2547', (string) $f01['schema_sha256']);

        // Explicit bidirectional table (zero regex fallback)
        self::assertSame(self::F01_LOGICAL_NAME, CanonicalToolRegistry::resolveAifinaLogicalName(self::F01_REMOTE_NAME));
        self::assertSame(self::F01_REMOTE_NAME, CanonicalToolRegistry::resolveAifinaRemoteName(self::F01_LOGICAL_NAME));
        self::assertNull(CanonicalToolRegistry::resolveAifinaLogicalName('aifina_get_counterparty_balance'));
        self::assertNull(CanonicalToolRegistry::resolveAifinaRemoteName('aifina.get_counterparty_balance'));

        // Mismatched logical name for explicit F01 wire tool MUST fail closed
        $freshRegistry = new CanonicalToolRegistry(new ToolSchemaValidator(), $this->makeCanonicalJson());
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

        // Direct CallToolResult payload (exact structure from f01-dual-pin-and-parity.vectors.json)
        $directRaw = $this->makeGoldenValidRawResponse(wrapJsonRpc: false);
        $canonicalDirect = $verifier->verifyRawResponse(
            remoteToolName: self::F01_REMOTE_NAME,
            rawJsonBody: $directRaw,
            expectedOrgId: self::GOLDEN_ORG_ID,
            expectedDealUuid: self::GOLDEN_DEAL_UUID,
            httpStatus: 200,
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
        );
        self::assertSame(self::GOLDEN_CANONICAL_TEXT, $canonicalRpc);
    }

    #[Test]
    public function f01Neg1FailsClosedWhenStructuredContentDivergesFromContentText(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();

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

        // F01-NEG-3: isError=true with valid payload present
        $payload = str_replace('"isError":false', '"isError":true', $this->makeGoldenValidRawResponse(wrapJsonRpc: true));

        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $payload,
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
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

        // F01-NEG-4: payload orgId belongs to Company A, caller expects Company B
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                $validRaw,
                self::COMPANY_B_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                200,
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
            );
            self::fail('Expected mismatched dealUuid to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.f01_deal_mismatch', $problem->errorCode);
        }
    }

    #[Test]
    public function f01Neg5FailsClosedOnHttp403MissingDeal404AndJsonRpcErrorNeverZeroDebt(): void
    {
        $verifier = AifinaFederationResponseVerifier::fromDefaultLockFile();

        // HTTP 403 -> fail closed, never zero debt
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '{"error":"forbidden"}',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
                403,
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

        // Step 0: Duplicate keys in outer JSON-RPC envelope -> fail closed
        try {
            (void) $verifier->verifyRawResponse(
                self::F01_REMOTE_NAME,
                '{"isError":false,"isError":false,"structuredContent":{},"content":[{"type":"text","text":"{}"}]}',
                self::GOLDEN_ORG_ID,
                self::GOLDEN_DEAL_UUID,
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

        $tamperedExecutor = new WireOperationMcpExecutor(
            catalog: $catalog,
            proxymaAifinaInvoker: static function () use (&$proxyCalls): array {
                ++$proxyCalls;

                return ['http_status' => 200, 'raw_body' => '{}'];
            },
            rfc8707AudienceTokenIssuer: static fn (): string => 'sibling_jwt:f01',
            liveAifinaSchemaProvider: static fn (): stdClass => $tamperedDesc,
            proxymaHmacSecret: 'test-hmac-secret-32-bytes-minimum',
            aifinaTenantOrgResolver: static fn (): string => self::GOLDEN_ORG_ID,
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

    private function makeCatalog(CanonicalToolRegistry $registry): DynamicToolsetCatalog
    {
        if (class_exists(\KnowKit\ContextCompilers\Compiler\PromptCacheCompiler::class)) {
            return new DynamicToolsetCatalog($registry);
        }

        // Pure unit fallback when running outside apps/ai vendor autoload (isolated worktree)
        $ref = new ReflectionClass(DynamicToolsetCatalog::class);
        /** @var DynamicToolsetCatalog $catalog */
        $catalog = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('registry')->setValue($catalog, $registry);
        $ref->getProperty('liveAuthzEpochReader')->setValue($catalog, null);
        $ref->getProperty('liveEntitlementReader')->setValue($catalog, null);
        $ref->getProperty('mcpNotificationSink')->setValue($catalog, null);

        return $catalog;
    }

    private function makeF01Scope(): FlexMcpScopeContext
    {
        $accountId = '01950000-0000-7000-8000-000000000001';
        $companyId = '01950000-0000-7000-8000-000000000002';
        $actorId = '01950000-0000-7000-8000-000000000003';
        $roleId = '01950000-0000-7000-8000-000000000004';
        $seats = ['app:accounting'];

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
            accountTariffSlots: ['plan:base', 'app:accounting'],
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
