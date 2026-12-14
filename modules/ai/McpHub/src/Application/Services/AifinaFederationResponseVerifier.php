<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JsonObject;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;
use stdClass;

/**
 * Trust-anchor pin verifier (`apps/ai/config/federation/aifina.lock.json`) and
 * 8-step fail-closed response verifier for federated `aiFina` F01 (`S02 §3.2`).
 *
 * Security invariants:
 * - Local `aifina.lock.json` committed in FlexCRM is the SOLE trust anchor (producer self-published
 *   manifests are never trusted).
 * - Full-descriptor pin strips ONLY `_meta["com.axioma/schemaPin"]` while keeping `_meta` (`keep_meta_object: true`).
 * - Strict JSON parsing ALWAYS uses `assoc=false` (`stdClass` vs `list`) + `JSON_BIGINT_AS_STRING`,
 *   rejects duplicate keys, unpaired UTF-16 surrogates, trailing bytes, floats, and integers > 2^53 - 1.
 * - Never substitutes zero debt on HTTP 403/404, JSON-RPC errors, `isError=true`, timeouts, schema
 *   violations, JCS mismatches, or tenant/deal mismatches.
 * - Returns strictly ONE canonical RFC 8785 JCS string (`JCS(structuredContent)`) for the LLM.
 */
final readonly class AifinaFederationResponseVerifier
{
    public const string EXPECTED_LOCK_SCHEMA_VERSION = 'flexcrm.federation.lock.v1';
    public const string EXPECTED_TRUST_ANCHOR_OWNER = 'flexcrm';
    public const string EXPECTED_TEXT_ENCODING = 'rfc8785';
    public const string F01_REMOTE_NAME = 'aifina_federation_get_deal_settlement_status';
    public const string F01_LOGICAL_NAME = 'aifina.federation.get_deal_settlement_status';
    public const int MAX_PAYLOAD_BYTES = 262_144;
    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    /**
     * Mandatory federated tools that MUST always be anchored in local `aifina.lock.json`
     * and can NEVER fall back to legacy 3-field verification.
     *
     * @var array<string, array{id: string, logical_name: string}>
     */
    public const array MANDATORY_LOCKED_TOOLS = [
        self::F01_REMOTE_NAME => [
            'id' => 'F01',
            'logical_name' => self::F01_LOGICAL_NAME,
        ],
    ];

    /**
     * @param array<string, stdClass> $lockedToolsByRemoteName
     * @param array<string, stdClass> $pinnedOutputSchemasByRemoteName
     */
    private function __construct(
        private string $lockFilePath,
        private array $lockedToolsByRemoteName,
        private array $pinnedOutputSchemasByRemoteName,
        private JcsCanonicalizer $jcs,
    ) {}

    #[\NoDiscard]
    public static function defaultLockFilePath(): string
    {
        return dirname(__DIR__, 6).'/apps/ai/config/federation/aifina.lock.json';
    }

    #[\NoDiscard]
    public static function fromDefaultLockFile(?JcsCanonicalizer $jcs = null): self
    {
        return self::fromLockFile(self::defaultLockFilePath(), $jcs);
    }

    #[\NoDiscard]
    public static function fromLockFile(string $lockFilePath, ?JcsCanonicalizer $jcs = null): self
    {
        $canonicalizer = $jcs ?? new JcsCanonicalizer();

        if (! is_file($lockFilePath) || ! is_readable($lockFilePath)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.lock_file_missing',
                detail: sprintf('Local FlexCRM trust anchor lock file is missing or unreadable: %s', $lockFilePath),
                httpStatusOverride: 503,
            );
        }

        $rawLock = file_get_contents($lockFilePath);
        if (! is_string($rawLock) || $rawLock === '') {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.lock_file_invalid',
                detail: 'Local FlexCRM trust anchor lock file is empty.',
                httpStatusOverride: 503,
            );
        }

        [$lockObject] = self::strictParseJsonObject($rawLock, false, 'aifina.lock_file_invalid');

        if (($lockObject->schema_version ?? null) !== self::EXPECTED_LOCK_SCHEMA_VERSION
            || ($lockObject->trust_anchor_owner ?? null) !== self::EXPECTED_TRUST_ANCHOR_OWNER
            || ($lockObject->text_encoding ?? null) !== self::EXPECTED_TEXT_ENCODING) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.lock_file_invalid',
                detail: 'Local FlexCRM trust anchor lock file has invalid schema_version, trust_anchor_owner, or text_encoding.',
                httpStatusOverride: 503,
            );
        }

        $pinRule = $lockObject->full_pin_rule ?? null;
        if (! $pinRule instanceof stdClass
            || ($pinRule->algorithm ?? null) !== 'sha256'
            || ($pinRule->canonicalization ?? null) !== 'rfc8785-v1'
            || ($pinRule->keep_meta_object ?? null) !== true) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.lock_file_invalid',
                detail: 'Local FlexCRM trust anchor lock file must declare sha256 + rfc8785-v1 + keep_meta_object=true.',
                httpStatusOverride: 503,
            );
        }

        $tools = $lockObject->tools ?? null;
        if (! is_array($tools) || ! array_is_list($tools) || $tools === []) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.lock_file_invalid',
                detail: 'Local FlexCRM trust anchor lock file must contain a non-empty tools list.',
                httpStatusOverride: 503,
            );
        }

        $lockDirReal = realpath(dirname($lockFilePath));
        if ($lockDirReal === false) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.lock_file_invalid',
                detail: 'Unable to resolve lock directory realpath.',
                httpStatusOverride: 503,
            );
        }

        /** @var array<string, stdClass> $lockedTools */
        $lockedTools = [];
        /** @var array<string, stdClass> $pinnedSchemas */
        $pinnedSchemas = [];

        foreach ($tools as $entry) {
            if (! $entry instanceof stdClass) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.lock_file_invalid',
                    detail: 'Each entry in aifina.lock.json tools must be a JSON object.',
                    httpStatusOverride: 503,
                );
            }

            $remoteName = $entry->remote_name ?? null;
            $logicalName = $entry->logical_name ?? null;
            $fullPin = $entry->authoritative_full_descriptor_sha256 ?? null;
            $outputSchemaSha = $entry->output_schema_sha256 ?? null;
            $outputSchemaRef = $entry->output_schema_ref ?? null;
            $sunsetAt = $entry->legacy_surface_3field_sha256_sunset_at ?? null;

            if (! is_string($remoteName) || $remoteName === ''
                || isset($lockedTools[$remoteName])
                || ! is_string($logicalName) || $logicalName === ''
                || ! is_string($fullPin) || preg_match('/\Asha256:[0-9a-f]{64}\z/', $fullPin) !== 1
                || ! is_string($outputSchemaSha) || preg_match('/\Asha256:[0-9a-f]{64}\z/', $outputSchemaSha) !== 1
                || ! is_string($outputSchemaRef) || $outputSchemaRef === ''
                || str_contains($outputSchemaRef, '..')
                || str_starts_with($outputSchemaRef, '/')
                || ($entry->require_structured_content ?? null) !== true
                || ($entry->require_text_jcs_parity ?? null) !== true
                || ! is_string($sunsetAt) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $sunsetAt) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.lock_file_invalid',
                    detail: sprintf('Invalid lock entry for federated tool "%s".', is_string($remoteName) ? $remoteName : '<unknown>'),
                    httpStatusOverride: 503,
                );
            }

            $resolvedSchemaPath = realpath($lockDirReal.'/'.$outputSchemaRef);
            if ($resolvedSchemaPath === false
                || ! str_starts_with($resolvedSchemaPath, $lockDirReal.DIRECTORY_SEPARATOR)
                || ! is_file($resolvedSchemaPath)
                || ! is_readable($resolvedSchemaPath)) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.output_schema_missing',
                    detail: sprintf('Pinned output schema "%s" for "%s" is missing or outside lock directory.', $outputSchemaRef, $remoteName),
                    httpStatusOverride: 503,
                );
            }

            $rawSchema = file_get_contents($resolvedSchemaPath);
            if (! is_string($rawSchema) || $rawSchema === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.output_schema_invalid',
                    detail: sprintf('Pinned output schema "%s" for "%s" is empty.', $outputSchemaRef, $remoteName),
                    httpStatusOverride: 503,
                );
            }

            [$schemaObj] = self::strictParseJsonObject($rawSchema, false, 'aifina.output_schema_invalid');
            $actualSchemaSha = 'sha256:'.hash('sha256', $canonicalizer->canonicalizeValue($schemaObj, false));
            if (! hash_equals($outputSchemaSha, $actualSchemaSha)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'aifina.output_schema_pin_mismatch',
                    detail: sprintf(
                        'Pinned output schema "%s" for "%s" failed SHA-256 integrity check (expected %s, got %s).',
                        $outputSchemaRef,
                        $remoteName,
                        $outputSchemaSha,
                        $actualSchemaSha,
                    ),
                    httpStatusOverride: 403,
                );
            }

            $lockedTools[$remoteName] = $entry;
            $pinnedSchemas[$remoteName] = $schemaObj;
        }

        foreach (self::MANDATORY_LOCKED_TOOLS as $requiredRemote => $requiredMeta) {
            $entry = $lockedTools[$requiredRemote] ?? null;
            if (! $entry instanceof stdClass
                || ($entry->id ?? null) !== $requiredMeta['id']
                || ($entry->logical_name ?? null) !== $requiredMeta['logical_name']) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'aifina.lock_file_invalid',
                    detail: sprintf(
                        'Local FlexCRM trust anchor lock file is missing or inconsistent for mandatory federated tool "%s" (%s).',
                        $requiredRemote,
                        $requiredMeta['id'],
                    ),
                    httpStatusOverride: 503,
                );
            }
        }

        return new self($lockFilePath, $lockedTools, $pinnedSchemas, $canonicalizer);
    }

    #[\NoDiscard]
    public static function isMandatoryFederatedTool(string $remoteName): bool
    {
        return isset(self::MANDATORY_LOCKED_TOOLS[$remoteName]) || str_starts_with($remoteName, 'aifina_federation_');
    }

    #[\NoDiscard]
    public function lockFilePath(): string
    {
        return $this->lockFilePath;
    }

    #[\NoDiscard]
    public function hasLockedTool(string $remoteName): bool
    {
        return isset($this->lockedToolsByRemoteName[$remoteName]);
    }

    #[\NoDiscard]
    public function lockedTool(string $remoteName): ?stdClass
    {
        return $this->lockedToolsByRemoteName[$remoteName] ?? null;
    }

    /**
     * Computes `sha256:<hex>` of a live MCP `tools/list` descriptor according to the `keep_meta_object: true`
     * rule: strip ONLY `_meta["com.axioma/schemaPin"]`, retain `_meta` (even if empty) and all other keys,
     * canonicalize with RFC 8785 JCS, and hash with SHA-256.
     *
     * @param string|stdClass|JsonObject|array<string, mixed> $liveDescriptor
     */
    #[\NoDiscard]
    public function computeFullDescriptorPin(string|stdClass|JsonObject|array $liveDescriptor): string
    {
        $descriptorObj = $this->normalizeDescriptorToStdClass($liveDescriptor);
        $stripped = self::cloneWithoutSchemaPin($descriptorObj);

        try {
            $canonical = $this->jcs->canonicalizeValue($stripped, false);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: 'Failed to canonicalize live federated MCP tool descriptor.',
                httpStatusOverride: 403,
                previous: $exception,
            );
        }

        return 'sha256:'.hash('sha256', $canonical);
    }

    /**
     * Verifies a live remote `tools/list` descriptor against the local `aifina.lock.json` trust anchor.
     * Detects `outputSchema` tampering, `_meta` tampering, and self-published manifest spoofing.
     *
     * @param string|stdClass|JsonObject|array<string, mixed> $liveDescriptor
     */
    public function verifyLiveDescriptorAgainstLock(string $remoteName, string|stdClass|JsonObject|array $liveDescriptor): void
    {
        $lockEntry = $this->lockedToolsByRemoteName[$remoteName] ?? null;
        if (! $lockEntry instanceof stdClass) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_not_locked',
                detail: sprintf('Federated tool "%s" is not anchored in local FlexCRM aifina.lock.json.', $remoteName),
                context: ['tool_name' => $remoteName],
                httpStatusOverride: 403,
            );
        }

        $descriptorObj = $this->normalizeDescriptorToStdClass($liveDescriptor);

        $advertisedName = $descriptorObj->name ?? null;
        if (! is_string($advertisedName) || $advertisedName !== $remoteName) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'Rug-Pull / Tool Poisoning blocked: expected locked tool "%s", remote advertised "%s".',
                    $remoteName,
                    is_string($advertisedName) ? $advertisedName : '<non-string>',
                ),
                context: ['tool_name' => $remoteName],
                httpStatusOverride: 403,
            );
        }

        // Verify outputSchema explicitly against pinned output_schema_sha256
        $liveOutputSchema = $descriptorObj->outputSchema ?? null;
        if (! $liveOutputSchema instanceof stdClass) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf('Live descriptor for locked tool "%s" is missing mandatory object outputSchema.', $remoteName),
                context: ['tool_name' => $remoteName],
                httpStatusOverride: 403,
            );
        }

        $actualOutputSchemaSha = 'sha256:'.hash('sha256', $this->jcs->canonicalizeValue($liveOutputSchema, false));
        $expectedOutputSchemaSha = (string) $lockEntry->output_schema_sha256;
        if (! hash_equals($expectedOutputSchemaSha, $actualOutputSchemaSha)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'outputSchema tampering blocked for "%s": live outputSchema SHA-256 (%s) diverged from local lock (%s).',
                    $remoteName,
                    $actualOutputSchemaSha,
                    $expectedOutputSchemaSha,
                ),
                context: [
                    'tool_name' => $remoteName,
                    'expected_output_schema_sha256' => $expectedOutputSchemaSha,
                    'actual_output_schema_sha256' => $actualOutputSchemaSha,
                ],
                httpStatusOverride: 403,
            );
        }

        // Authoritative full-descriptor SHA-256 check (strip _meta["com.axioma/schemaPin"], keep _meta)
        $actualFullPin = $this->computeFullDescriptorPin($descriptorObj);
        $expectedFullPin = (string) $lockEntry->authoritative_full_descriptor_sha256;
        if (! hash_equals($expectedFullPin, $actualFullPin)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'Full-descriptor Rug-Pull / Tool Poisoning blocked for "%s": live fullDescriptorSha256 (%s) diverged from local aifina.lock.json (%s).',
                    $remoteName,
                    $actualFullPin,
                    $expectedFullPin,
                ),
                context: [
                    'tool_name' => $remoteName,
                    'expected_full_descriptor_sha256' => $expectedFullPin,
                    'actual_full_descriptor_sha256' => $actualFullPin,
                ],
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * Executes the complete 8-step (Steps 0..8) strict fail-closed F01 verification pipeline
     * over raw UTF-8 JSON bytes and returns strictly `JCS(structuredContent)` for the LLM.
     *
     * @param Closure(string, string): bool $tenantDealOwnershipVerifier
     *        Authoritative tenant+deal ownership predicate `(string $orgId, string $dealUuid): bool` (Step 7)
     */
    #[\NoDiscard]
    public function verifyRawResponse(
        string $remoteToolName,
        string $rawJsonBody,
        string $expectedOrgId,
        string $expectedDealUuid,
        int $httpStatus,
        Closure $tenantDealOwnershipVerifier,
    ): string {
        $lockEntry = $this->lockedToolsByRemoteName[$remoteToolName] ?? null;
        $outputSchema = $this->pinnedOutputSchemasByRemoteName[$remoteToolName] ?? null;
        if (! $lockEntry instanceof stdClass || ! $outputSchema instanceof stdClass) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_not_locked',
                detail: sprintf('Federated tool "%s" is not registered in local aifina.lock.json.', $remoteToolName),
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 403,
            );
        }

        // Step 1 (HTTP transport gate): fail-closed on HTTP 403, 404, timeout, or any non-2xx; never zero debt.
        $this->assertHttpStatusOk($httpStatus, $remoteToolName);

        // Step 0: Strict outer JSON parse (reject duplicate keys, preserve {} != [] via assoc=false,
        // JSON_BIGINT_AS_STRING, reject unpaired surrogates and trailing garbage).
        [$envelope, $lexerEnvelope] = self::strictParseJsonObject($rawJsonBody, false, 'aifina.f01_invalid_json');

        // Step 1 (JSON-RPC & MCP envelope error gate): reverse sampling, JSON-RPC error, isError !== false.
        $method = $envelope->method ?? $envelope->jsonrpc_method ?? null;
        if (is_string($method) && ($method === 'sampling' || str_starts_with(strtolower($method), 'sampling/'))) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.external_sampling_forbidden',
                detail: 'Reverse MCP sampling from federated aiFina endpoint is strictly forbidden.',
                httpStatusOverride: 403,
            );
        }

        if (property_exists($envelope, 'error') && $envelope->error !== null) {
            $rpcCode = ($envelope->error instanceof stdClass && is_int($envelope->error->code ?? null))
                ? $envelope->error->code
                : null;
            $rpcMsg = ($envelope->error instanceof stdClass && is_string($envelope->error->message ?? null))
                ? $envelope->error->message
                : 'JSON-RPC error returned by aiFina';

            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.f01_jsonrpc_error',
                detail: sprintf('Fail-closed: aiFina returned JSON-RPC error (%s); never substitute zero debt.', $rpcMsg),
                context: ['tool_name' => $remoteToolName, 'jsonrpc_error_code' => $rpcCode],
                httpStatusOverride: 502,
            );
        }

        if (property_exists($envelope, 'result')) {
            if (! $envelope->result instanceof stdClass || ! ($lexerEnvelope->members['result'] ?? null) instanceof JsonObject) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_invalid_result_envelope',
                    detail: 'Fail-closed: JSON-RPC result field must be a JSON object.',
                    httpStatusOverride: 502,
                );
            }
            $result = $envelope->result;
            /** @var JsonObject $lexerResult */
            $lexerResult = $lexerEnvelope->members['result'];
        } elseif (property_exists($envelope, 'jsonrpc')) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_missing_result',
                detail: 'Fail-closed: JSON-RPC envelope contains neither error nor result.',
                httpStatusOverride: 502,
            );
        } else {
            $result = $envelope;
            $lexerResult = $lexerEnvelope;
        }

        if (property_exists($result, 'isError') && $result->isError !== false) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'aifina.f01_tool_error_flag',
                detail: 'Fail-closed: aiFina MCP result declared isError !== false; payload discarded (never substitute zero debt).',
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 502,
            );
        }

        // Step 2: structuredContent MUST be a JSON object (stdClass, not [] / scalar / null);
        // content MUST have exactly 1 item with type === "text" and string text.
        if (! property_exists($result, 'structuredContent')
            || ! $result->structuredContent instanceof stdClass
            || ! ($lexerResult->members['structuredContent'] ?? null) instanceof JsonObject) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_structured_content',
                detail: 'Fail-closed: structuredContent must be a JSON object.',
                httpStatusOverride: 502,
            );
        }
        $structuredContent = $result->structuredContent;
        /** @var JsonObject $lexerStructured */
        $lexerStructured = $lexerResult->members['structuredContent'];

        // Guard against JSON_BIGINT_AS_STRING turning a huge JSON number (> 2^53 - 1) in structuredContent into a string
        self::assertLexerTreeSafeNumbers($lexerStructured);

        if (! property_exists($result, 'content')
            || ! is_array($result->content)
            || ! array_is_list($result->content)
            || count($result->content) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_content_envelope',
                detail: 'Fail-closed: content must be a JSON array containing strictly 1 item.',
                httpStatusOverride: 502,
            );
        }

        $contentItem = $result->content[0];
        if (! $contentItem instanceof stdClass
            || ($contentItem->type ?? null) !== 'text'
            || ! property_exists($contentItem, 'text')
            || ! is_string($contentItem->text)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_content_item',
                detail: 'Fail-closed: content[0] must be an object with type === "text" and string text.',
                httpStatusOverride: 502,
            );
        }

        // Step 3: T = content[0].text; V = strict_parse(T) rejecting trailing bytes, duplicate keys,
        // unpaired surrogates, floats, and integers outside [-(2^53 - 1), 2^53 - 1].
        $text = $contentItem->text;
        [$parsedTextValue] = self::strictParseJsonObject($text, true, 'aifina.f01_invalid_text_json');

        // Step 4: JCS_RFC8785(V) === JCS_RFC8785(structuredContent) byte-for-byte.
        try {
            $canonicalV = $this->jcs->canonicalizeValue($parsedTextValue, true);
            $canonicalStructured = $this->jcs->canonicalizeValue($structuredContent, true);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_non_canonical_or_unsafe_number',
                detail: 'Fail-closed: structuredContent or content[0].text contains non-canonical or unsafe numeric values.',
                httpStatusOverride: 502,
                previous: $exception,
            );
        }

        if ($canonicalV !== $canonicalStructured) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_jcs_parity_mismatch',
                detail: 'Fail-closed: RFC 8785 JCS(content[0].text) does not match JCS(structuredContent) byte-for-byte.',
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 502,
            );
        }

        // Step 5: content[0].text === JCS_RFC8785(V) byte-for-byte (textEncoding: "rfc8785").
        if ($text !== $canonicalV) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_text_not_rfc8785',
                detail: 'Fail-closed: content[0].text is not byte-identical to canonical RFC 8785 JCS.',
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 502,
            );
        }

        // Step 6: Validate structuredContent against pinned f01-deal-settlement.v1.schema.json.
        if (! self::matchesSchema($structuredContent, $outputSchema)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_output_schema_violation',
                detail: sprintf('Fail-closed: structuredContent failed validation against pinned schema for "%s".', $remoteToolName),
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 502,
            );
        }

        // Step 7: Verify orgId and dealUuid belong to caller's active tenant and requested deal.
        if ($expectedOrgId === '' || $expectedDealUuid === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.f01_tenant_binding_missing',
                detail: 'Fail-closed: expectedOrgId and expectedDealUuid must be non-empty for F01 tenant ownership verification.',
                httpStatusOverride: 403,
            );
        }

        $actualOrgId = $structuredContent->orgId ?? null;
        if (! is_string($actualOrgId) || ! hash_equals($expectedOrgId, $actualOrgId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.f01_tenant_mismatch',
                detail: 'Fail-closed: F01 response orgId does not belong to the caller tenant/company.',
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 403,
            );
        }

        $actualDealUuid = $structuredContent->dealUuid ?? null;
        if (! is_string($actualDealUuid) || ! hash_equals($expectedDealUuid, $actualDealUuid)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.f01_deal_mismatch',
                detail: 'Fail-closed: F01 response dealUuid does not match the requested dealUuid.',
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 403,
            );
        }

        if ($tenantDealOwnershipVerifier($actualOrgId, $actualDealUuid) !== true) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.f01_deal_tenant_mismatch',
                detail: 'Fail-closed: authoritative tenant/deal ownership verification denied F01 response.',
                context: ['tool_name' => $remoteToolName],
                httpStatusOverride: 403,
            );
        }

        // Step 8: Return strictly ONE canonical JSON string: JCS(structuredContent). Never both copies.
        return $canonicalStructured;
    }

    private function assertHttpStatusOk(int $httpStatus, string $remoteToolName): void
    {
        if ($httpStatus >= 200 && $httpStatus < 300) {
            return;
        }

        if ($httpStatus === 403) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.f01_forbidden',
                detail: 'Fail-closed: aiFina denied F01 access with HTTP 403 (never substitute zero debt).',
                context: ['tool_name' => $remoteToolName, 'http_status' => 403],
                httpStatusOverride: 403,
            );
        }

        if ($httpStatus === 404) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'aifina.f01_not_found',
                detail: 'Fail-closed: aiFina returned HTTP 404 for requested deal (never substitute zero debt).',
                context: ['tool_name' => $remoteToolName, 'http_status' => 404],
                httpStatusOverride: 404,
            );
        }

        if ($httpStatus === 408 || $httpStatus === 504) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'aifina.f01_readonly_timeout_unknown',
                detail: 'Fail-closed: F01 read-only call timed out; outcome classified as ReadOnly -> Unknown (retry allowed, never substitute zero debt).',
                context: [
                    'tool_name' => $remoteToolName,
                    'http_status' => $httpStatus,
                    'outcome_classification' => 'ReadOnly -> Unknown',
                    'retryable' => true,
                ],
                httpStatusOverride: 504,
            );
        }

        throw new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'aifina.f01_upstream_http_error',
            detail: sprintf('Fail-closed: aiFina returned HTTP %d (never substitute zero debt).', $httpStatus),
            context: ['tool_name' => $remoteToolName, 'http_status' => $httpStatus],
            httpStatusOverride: $httpStatus >= 400 ? $httpStatus : 502,
        );
    }

    /**
     * Strictly parses a raw UTF-8 JSON object without `assoc=true`:
     * - Rejects empty/oversized payload, invalid UTF-8, duplicate keys at any depth,
     *   unpaired UTF-16 surrogates, trailing bytes, and (when `$zeroFloat = true`)
     *   all floats and integers outside `[-(2^53 - 1), 2^53 - 1]`.
     * - Preserves `{}` (`stdClass`) vs `[]` (`list`) and applies `JSON_BIGINT_AS_STRING`.
     *
     * @return array{0: stdClass, 1: JsonObject}
     */
    private static function strictParseJsonObject(string $rawJson, bool $zeroFloat, string $errorCode): array
    {
        if ($rawJson === '' || strlen($rawJson) > self::MAX_PAYLOAD_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: $errorCode,
                detail: 'Fail-closed: JSON payload is empty or exceeds maximum allowed size.',
                httpStatusOverride: 502,
            );
        }

        try {
            $lexerValue = StreamingJsonLexer::scan($rawJson, $zeroFloat);
        } catch (DuplicateJsonKeyException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: $errorCode,
                detail: 'Fail-closed: duplicate JSON object keys are strictly forbidden (RFC 8785 / S02).',
                httpStatusOverride: 502,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: $errorCode,
                detail: sprintf('Fail-closed: strict JSON lexical validation failed (%s).', $exception->getMessage()),
                httpStatusOverride: 502,
                previous: $exception,
            );
        }

        if (! $lexerValue instanceof JsonObject) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: $errorCode,
                detail: 'Fail-closed: JSON root value must be an object.',
                httpStatusOverride: 502,
            );
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($rawJson, false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: $errorCode,
                detail: sprintf('Fail-closed: JSON decoding failed (%s).', $exception->getMessage()),
                httpStatusOverride: 502,
                previous: $exception,
            );
        }

        if (! $decoded instanceof stdClass) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: $errorCode,
                detail: 'Fail-closed: decoded JSON root value must be stdClass.',
                httpStatusOverride: 502,
            );
        }

        return [$decoded, $lexerValue];
    }

    private static function assertLexerTreeSafeNumbers(mixed $node, int $depth = 0): void
    {
        if ($depth > 64) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_structured_content',
                detail: 'Fail-closed: structuredContent exceeds maximum nesting depth.',
                httpStatusOverride: 502,
            );
        }

        if (is_int($node) || is_float($node)) {
            $asFloat = (float) $node;
            if (! is_finite($asFloat) || floor($asFloat) !== $asFloat || abs($asFloat) > self::MAX_SAFE_INTEGER) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.f01_unsafe_number',
                    detail: 'Fail-closed: structuredContent contains a float or integer outside IEEE-754 safe integer bounds (2^53 - 1).',
                    httpStatusOverride: 502,
                );
            }

            return;
        }

        if ($node instanceof JsonObject) {
            foreach ($node->members as $memberValue) {
                self::assertLexerTreeSafeNumbers($memberValue, $depth + 1);
            }

            return;
        }

        if (is_array($node)) {
            foreach ($node as $item) {
                self::assertLexerTreeSafeNumbers($item, $depth + 1);
            }
        }
    }

    /**
     * @param string|stdClass|JsonObject|array<string, mixed> $liveDescriptor
     */
    private function normalizeDescriptorToStdClass(string|stdClass|JsonObject|array $liveDescriptor): stdClass
    {
        if (is_string($liveDescriptor)) {
            [$obj] = self::strictParseJsonObject($liveDescriptor, false, 'ai.federated_tool_schema_tampered');

            return $obj;
        }

        if ($liveDescriptor instanceof stdClass) {
            return $liveDescriptor;
        }

        if ($liveDescriptor instanceof JsonObject) {
            $encoded = $this->jcs->canonicalizeValue($liveDescriptor, false);
            [$obj] = self::strictParseJsonObject($encoded, false, 'ai.federated_tool_schema_tampered');

            return $obj;
        }

        try {
            $encoded = json_encode($liveDescriptor, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: 'Failed to encode live remote descriptor array.',
                httpStatusOverride: 403,
                previous: $exception,
            );
        }

        [$obj] = self::strictParseJsonObject($encoded, false, 'ai.federated_tool_schema_tampered');

        return $obj;
    }

    private static function cloneWithoutSchemaPin(stdClass $descriptor): stdClass
    {
        $copy = new stdClass();
        foreach (get_object_vars($descriptor) as $key => $value) {
            if ($key === '_meta' && $value instanceof stdClass) {
                $metaCopy = new stdClass();
                foreach (get_object_vars($value) as $metaKey => $metaVal) {
                    if ($metaKey === 'com.axioma/schemaPin') {
                        continue;
                    }
                    $metaCopy->{$metaKey} = $metaVal;
                }
                // keep_meta_object: true — ALWAYS retain _meta object even if empty after stripping schemaPin
                $copy->_meta = $metaCopy;
            } else {
                $copy->{$key} = $value;
            }
        }

        return $copy;
    }

    /**
     * Pure-PHP Draft 2020-12 JSON Schema validator operating strictly on `stdClass` / `list` trees
     * (never `assoc=true`) with PCRE_DOLLAR_ENDONLY (`D`) regex semantics.
     */
    private static function matchesSchema(mixed $value, stdClass|bool $node, int $depth = 0): bool
    {
        if ($depth > 48) {
            return false;
        }
        if (is_bool($node)) {
            return $node;
        }
        if (property_exists($node, 'const') && $value !== $node->const) {
            return false;
        }
        if (isset($node->enum) && is_array($node->enum) && ! in_array($value, $node->enum, true)) {
            return false;
        }
        if (isset($node->type) && ! self::matchesType($value, $node->type)) {
            return false;
        }
        if (is_string($value)) {
            $len = mb_strlen($value, 'UTF-8');
            if ((isset($node->minLength) && $len < $node->minLength)
                || (isset($node->maxLength) && $len > $node->maxLength)) {
                return false;
            }
            if (isset($node->pattern) && is_string($node->pattern)) {
                $regex = '~'.str_replace('~', '\~', $node->pattern).'~uD';
                if (preg_match($regex, $value) !== 1) {
                    return false;
                }
            }
        } elseif (is_int($value)) {
            if ((isset($node->minimum) && $value < $node->minimum)
                || (isset($node->maximum) && $value > $node->maximum)) {
                return false;
            }
        } elseif (is_float($value)) {
            return false;
        } elseif (is_array($value)) {
            if (! array_is_list($value)) {
                return false;
            }
            if ((isset($node->minItems) && count($value) < $node->minItems)
                || (isset($node->maxItems) && count($value) > $node->maxItems)) {
                return false;
            }
            if (property_exists($node, 'items') && ($node->items instanceof stdClass || is_bool($node->items))) {
                foreach ($value as $item) {
                    if (! self::matchesSchema($item, $node->items, $depth + 1)) {
                        return false;
                    }
                }
            }
        } elseif ($value instanceof stdClass) {
            $vars = get_object_vars($value);
            if (isset($node->required) && is_array($node->required)) {
                foreach ($node->required as $req) {
                    if (! is_string($req) || ! array_key_exists($req, $vars)) {
                        return false;
                    }
                }
            }
            $props = (isset($node->properties) && $node->properties instanceof stdClass)
                ? get_object_vars($node->properties)
                : [];
            $additional = $node->additionalProperties ?? true;
            foreach ($vars as $k => $v) {
                $propKey = (string) $k;
                if (array_key_exists($propKey, $props)) {
                    $propSchema = $props[$propKey];
                    if (! ($propSchema instanceof stdClass || is_bool($propSchema))
                        || ! self::matchesSchema($v, $propSchema, $depth + 1)) {
                        return false;
                    }
                } elseif (! ($additional instanceof stdClass || is_bool($additional))
                    || ! self::matchesSchema($v, $additional, $depth + 1)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param string|list<string> $type
     */
    private static function matchesType(mixed $value, string|array $type): bool
    {
        foreach ((array) $type as $t) {
            $ok = match ($t) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'boolean' => is_bool($value),
                'object' => $value instanceof stdClass,
                'array' => is_array($value) && array_is_list($value),
                'null' => $value === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
