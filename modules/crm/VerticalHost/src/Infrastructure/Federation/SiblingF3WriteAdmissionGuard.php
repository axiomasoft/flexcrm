<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

/**
 * Browser- and server-side F3 write-admission guard for `commerce.invoice.create_draft`
 * (`execution/24-commerce/tasks/C47a.md`, `specs/draft.md`, `Z285`, `Z288`, `Z292`).
 *
 * Strictly separate from `SiblingF1ReadOnlyGatewayGuard` so F1/F2 read targets NEVER gain write
 * capability. Default-disabled (`enabled = false`). Rejects foreign confirmations, F2/F1 targets,
 * `confirmInvoice` on read/legacy routes, unapproved background event delegation, over-quota or
 * unconfirmed `s6` seats, stale `m3`/`c4`/`p7` epochs, replayed `jti`, and company mismatches with
 * zero outbound writes, zero intents, zero drafts, zero leases, and zero dispatches.
 */
final readonly class SiblingF3WriteAdmissionGuard
{
    public const string PROFILE_F3 = 'f3_draft_v2';
    public const string OPERATION_CREATE_DRAFT = 'commerce.invoice.create_draft';
    public const string REQUIRED_WRITE_PERMISSION = 'doc.primary.draft';
    public const string ROUTE_TEMPLATE = '/api/v1/seams/sibling/deals/{dealUuid}/invoices/draft-v2';

    private const string UUID_V7_REGEX = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const string DRAFT_V2_PATH_REGEX = '#\A/api/v1/seams/sibling/deals/('.self::UUID_V7_REGEX.')/invoices/draft-v2\z#';
    private const string LEGACY_WRITE_PATH_REGEX = '#\A/api/v1/seams/sibling/deals/('.self::UUID_V7_REGEX.')/invoices\z#';

    private const array FORBIDDEN_CLIENT_HEADERS = [
        'x-axioma-sibling-token',
        'x-sibling-token',
        'x-flex-sibling-token',
        'x-sibling-access-token',
        'x-sibling-launch-token',
        'authorization',
        'proxy-authorization',
        'forwarded',
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-port',
        'x-forwarded-prefix',
        'x-forwarded-uri',
        'x-forwarded-scheme',
        'x-forwarded-for',
        'x-original-host',
        'x-original-url',
        'x-rewrite-url',
        'x-host',
        'x-http-method-override',
        'x-method-override',
        'x-installation-id',
        'x-flex-installation-id',
    ];

    /** @var list<string> Strict outbound allowlist; cookies, CSRF, Origin, Host, Referer, and Fetch Metadata never leave. */
    private const array ALLOWED_OUTBOUND_HEADERS = [
        'accept',
        'content-type',
        'x-correlation-id',
        'traceparent',
    ];

    /** @var list<string> Exact binding keys required inside Paritone v1 `request_binding` for F3. */
    private const array REQUIRED_BINDING_KEYS = [
        'assignment_epoch',
        'attempt_key',
        'basis_key_sha256',
        'body_digest_sha256',
        'body_sha256',
        'delegation_ref',
        'leader_mode',
        'mapping_version',
        'method',
        'operation',
        'profile',
        'seat_allocation_id',
        'seat_epoch',
        'snapshot_revision',
        'target',
    ];

    /**
     * @param list<string> $allowedOrigins Exact origins (scheme + host + optional non-default port).
     * @param list<string> $allowedIssuers
     */
    public function __construct(
        private array $allowedOrigins,
        private bool $enabled = false,
        private bool $backgroundDelegationApproved = false,
        private ?string $expectedInstallationId = null,
        private bool $requireHostHeader = false,
        private array $allowedIssuers = [ParitoneSiblingConfirmationV1::DEFAULT_ISSUER],
        private string $expectedAudience = ParitoneSiblingConfirmationV1::DEFAULT_AUDIENCE,
        private ParitoneSiblingConfirmationV1 $confirmationCodec = new ParitoneSiblingConfirmationV1(),
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Matches exclusively the dedicated F3 write route (`POST .../invoices/draft-v2`).
     *
     * @return ?array{operation: string, profile: string, deal_uuid: string, target: string}
     */
    #[\NoDiscard]
    public static function matchOperation(string $method, string $path): ?array
    {
        if (strtoupper(trim($method)) !== 'POST') {
            return null;
        }
        $matches = [];
        if (preg_match(self::DRAFT_V2_PATH_REGEX, $path, $matches) !== 1) {
            return null;
        }

        return [
            'operation' => self::OPERATION_CREATE_DRAFT,
            'profile' => self::PROFILE_F3,
            'deal_uuid' => $matches[1],
            'target' => $path,
        ];
    }

    /**
     * Evaluates and admits a single F3 `commerce.invoice.create_draft` request BEFORE any intent,
     * draft, lease, or outbound write is created.
     *
     * Consumes the confirmation `jti` from `$replayStore` (pass a store shared with read admission
     * to block cross-operation `jti` replay with `401`).
     *
     * @param array<string, string> $headers Client HTTP headers (browser-supplied tokens forbidden).
     * @param array<string, string> $verifyingKeysByKid Trusted Ed25519 verifying keys for Paritone v1.
     * @param list<string> $grantedCapabilities Active role capabilities (must include `doc.primary.draft`).
     * @param list<string> $visibleDirectionIds Allowed accounting `directionId`s for the active role.
     * @param array<string, array{expires_at_ms: int, method: string, target: string}> $replayStore
     * @return array{
     *   allowed: true,
     *   profile: string,
     *   operation: string,
     *   target: string,
     *   deal_uuid: string,
     *   basis_key_sha256: string,
     *   attempt_key: string,
     *   body_digest_sha256: string,
     *   snapshot_revision: int,
     *   leader_mode: 'command'|'event',
     *   delegation_ref: ?string,
     *   jti: string,
     *   kid: string,
     *   forwarded_headers: array<string, string>,
     *   versions: array{
     *     crm_policy_epoch: int,
     *     aifina_policy_epoch: int,
     *     mapping_version: int,
     *     assignment_epoch: int,
     *     app_seat_epoch: int,
     *     role_epoch: int,
     *     app_grant_epoch: int
     *   }
     * }
     */
    #[\NoDiscard]
    public function authorizeBeforeWrite(
        string $method,
        string $path,
        array $headers,
        string $rawBody,
        ?string $sessionId,
        ?string $expectedCsrfToken,
        OperationContext $ctx,
        string $targetProfile,
        string $confirmationToken,
        array $verifyingKeysByKid,
        int $nowUnix,
        array $grantedCapabilities,
        array $visibleDirectionIds,
        string $seatAllocationId,
        string $seatAccessMode,
        bool $seatReadOnlyOverQuota,
        bool $aifinaLeaseConfirmed,
        int $currentAifinaPolicyEpoch,
        int $currentMappingVersion,
        int $currentAssignmentEpoch,
        int $currentAppSeatEpoch,
        int $expectedAppSeatEpoch,
        int $roleEpoch,
        int $appGrantEpoch,
        array &$replayStore,
        ?string $configuredLeaderMode = null,
        ?string $installationId = null,
        ?string $requestedAction = null,
    ): array {
        if (! $this->enabled) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sibling.f3_profile_disabled',
                detail: 'F3 sibling draft-write profile is disabled.',
                httpStatusOverride: 503,
            );
        }

        // Reject F1/F2 targets or confirmInvoice outside dedicated F3 profile immediately.
        if ($targetProfile !== self::PROFILE_F3) {
            throw self::forbidden(
                'sibling.f3_target_profile_forbidden',
                sprintf('Profile "%s" cannot invoke F3 write operation "%s".', $targetProfile, self::OPERATION_CREATE_DRAFT),
            );
        }

        if ($sessionId === null || trim($sessionId) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'sibling.session_required',
                detail: 'Active CRM host session is required before F3 write admission.',
                httpStatusOverride: 401,
            );
        }

        $normalizedHeaders = $this->validateBrowserHeaders($headers, $installationId);
        $this->validatePathAndMethod($method, $path, $requestedAction);

        $csrf = $normalizedHeaders['x-csrf-token'] ?? '';
        if (
            $expectedCsrfToken === null
            || trim($expectedCsrfToken) === ''
            || $csrf === ''
            || ! hash_equals($expectedCsrfToken, $csrf)
        ) {
            throw self::forbidden(
                'sibling.csrf_invalid',
                'Valid CSRF token is required for F3 write admission.',
            );
        }

        $matched = self::matchOperation($method, $path);
        if ($matched === null) {
            throw self::forbidden('sibling.route_forbidden', 'Route is not allowlisted for F3 write admission.');
        }
        $dealUuid = $matched['deal_uuid'];

        // Explicit company + role context proof (zero fallback to accountId or actorUserId).
        if ($ctx->activeCompanyId === null || ! in_array($ctx->activeCompanyId->value, $ctx->visibleCompanyIds, true)) {
            throw self::forbidden(
                'vertical_host.active_company_required',
                'F3 write requires an explicit active company inside visibleCompanyIds.',
            );
        }
        if ($ctx->activeRoleId === null || hash_equals($ctx->actorUserId->value, $ctx->activeRoleId->value)) {
            throw self::forbidden(
                'vertical_host.active_role_required',
                'F3 write requires an explicit active role distinct from actorUserId.',
            );
        }
        if (! in_array(self::REQUIRED_WRITE_PERMISSION, $grantedCapabilities, true)) {
            throw self::forbidden(
                'access.missing_sibling_capability',
                sprintf('Active role lacks required "%s" write capability.', self::REQUIRED_WRITE_PERMISSION),
            );
        }

        // Personal seat (s6) + over-quota + confirmed Aifina lease verification (zero owner bypass).
        if (! $ctx->hasLicensedAppSlot(SiblingSsoDelegationService::TARIFF_SLOT_ACCOUNTING) || trim($seatAllocationId) === '') {
            throw self::forbidden(
                'entitlements.app_seat_required',
                'An active personal accounting seat (app:accounting) is required for F3 write.',
            );
        }
        if ($seatReadOnlyOverQuota || $seatAccessMode !== 'read_write') {
            throw self::forbidden(
                'sibling.f3_seat_read_only',
                'Read-only or grace_over_quota seat cannot initiate F3 write commands.',
            );
        }
        if (! $aifinaLeaseConfirmed) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.f3_aifina_lease_unconfirmed',
                detail: 'Confirmed Aifina seat lease is required; waiting does not release an occupied seat.',
                httpStatusOverride: 409,
            );
        }
        if (
            $currentAppSeatEpoch < 1
            || $expectedAppSeatEpoch < 1
            || $currentAppSeatEpoch !== $expectedAppSeatEpoch
            || $currentMappingVersion < 1
            || $currentAssignmentEpoch < 1
            || $currentAifinaPolicyEpoch < 1
        ) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'entitlements.app_seat_epoch_mismatch',
                detail: 'Seat version (s6), mapping version (m3), assignment epoch, or Aifina policy epoch is stale or unverified.',
                httpStatusOverride: 409,
            );
        }

        // Parse & verify C42b v2 payload, basis B, attemptKey k4, and JCS body digest h4.
        $parsed = $this->parseAndValidatePayload($rawBody, $ctx, $dealUuid, $visibleDirectionIds, $configuredLeaderMode);

        // Verify Paritone v1 Ed25519 JWS confirmation token (Zero Token Passthrough, TTL <= 45s, c4 & p7 epochs).
        $verified = $this->confirmationCodec->verify(
            token: $confirmationToken,
            verifyingKeysByKid: $verifyingKeysByKid,
            nowUnix: $nowUnix,
            allowedIssuers: $this->allowedIssuers,
            expectedAudience: $this->expectedAudience,
        );
        ParitoneSiblingConfirmationV1::checkPolicyEpoch($verified, $currentAifinaPolicyEpoch);

        if ($verified['sibling_policy_epoch'] !== $ctx->policyEpoch) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Confirmation CRM policy epoch (c4) does not match current context.',
                context: ['wire_code' => 'axioma.auth.policy_epoch_stale'],
                httpStatusOverride: 409,
            );
        }

        $claims = $verified['claims'];
        if (
            ! hash_equals($ctx->accountId->value, (string) ($claims['account_id'] ?? ''))
            || ! hash_equals($ctx->activeCompanyId->value, (string) ($claims['company_id'] ?? ''))
            || ! hash_equals($ctx->actorUserId->value, (string) ($claims['subject_id'] ?? ''))
            || ! hash_equals($ctx->activeRoleId->value, (string) ($claims['active_role_id'] ?? ''))
        ) {
            throw self::forbidden(
                'sibling.f3_confirmation_identity_mismatch',
                'Confirmation token identity or active company/role does not match current request context.',
            );
        }

        // Mode-specific actor & delegation enforcement.
        if ($parsed['leader_mode'] === 'command' && $verified['actor_kind'] !== 'human') {
            throw self::forbidden(
                'sibling.f3_human_actor_required',
                'Manual F3 command mode requires a human actor proof.',
            );
        }
        if ($parsed['leader_mode'] === 'event' && (! $this->backgroundDelegationApproved || $parsed['delegation_ref'] === null)) {
            throw self::forbidden(
                'sibling.f3_background_delegation_forbidden',
                'Background event creation is closed without approved delegation reference.',
            );
        }

        // Exact binding match against k4, h4, B, m3, assignment_epoch, seat, and mode.
        $expectedBinding = [
            'profile' => self::PROFILE_F3,
            'method' => 'POST',
            'operation' => self::OPERATION_CREATE_DRAFT,
            'target' => $path,
            'body_sha256' => hash('sha256', $parsed['canonical_body']),
            'basis_key_sha256' => $parsed['basis_key_sha256'],
            'attempt_key' => $parsed['attempt_key'],
            'body_digest_sha256' => $parsed['body_digest_sha256'],
            'snapshot_revision' => $parsed['snapshot_revision'],
            'leader_mode' => $parsed['leader_mode'],
            'delegation_ref' => $parsed['delegation_ref'],
            'mapping_version' => $currentMappingVersion,
            'assignment_epoch' => $currentAssignmentEpoch,
            'seat_allocation_id' => $seatAllocationId,
            'seat_epoch' => $currentAppSeatEpoch,
        ];
        $this->assertExactBinding($claims['request_binding'] ?? null, $expectedBinding);

        // Consume single-use jti atomically across ALL methods/operations (60s retention).
        $jti = (string) ($claims['jti'] ?? '');
        ParitoneSiblingConfirmationV1::consumeJtiSingleUse($replayStore, $jti, $nowUnix * 1000, 'POST', $path);

        $forwardedHeaders = [];
        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), self::ALLOWED_OUTBOUND_HEADERS, true)) {
                $forwardedHeaders[$name] = $value;
            }
        }

        return [
            'allowed' => true,
            'profile' => self::PROFILE_F3,
            'operation' => self::OPERATION_CREATE_DRAFT,
            'target' => $path,
            'deal_uuid' => $dealUuid,
            'basis_key_sha256' => $parsed['basis_key_sha256'],
            'attempt_key' => $parsed['attempt_key'],
            'body_digest_sha256' => $parsed['body_digest_sha256'],
            'snapshot_revision' => $parsed['snapshot_revision'],
            'leader_mode' => $parsed['leader_mode'],
            'delegation_ref' => $parsed['delegation_ref'],
            'jti' => $jti,
            'kid' => $verified['header']['kid'],
            'forwarded_headers' => $forwardedHeaders,
            'versions' => [
                'crm_policy_epoch' => $ctx->policyEpoch,
                'aifina_policy_epoch' => $currentAifinaPolicyEpoch,
                'mapping_version' => $currentMappingVersion,
                'assignment_epoch' => $currentAssignmentEpoch,
                'app_seat_epoch' => $currentAppSeatEpoch,
                'role_epoch' => $roleEpoch,
                'app_grant_epoch' => $appGrantEpoch,
            ],
        ];
    }

    /**
     * Produces a redacted refusal envelope recording active versions, recovery path, and zero effects.
     *
     * @param array{
     *   crm_policy_epoch: int,
     *   aifina_policy_epoch: int,
     *   mapping_version: int,
     *   assignment_epoch: int,
     *   app_seat_epoch: int,
     *   role_epoch: int,
     *   app_grant_epoch: int
     * } $versions
     * @return array{
     *   allowed: false,
     *   hidden: true,
     *   status: int,
     *   error_code: string,
     *   versions: array{
     *     crm_policy_epoch: int,
     *     aifina_policy_epoch: int,
     *     mapping_version: int,
     *     assignment_epoch: int,
     *     app_seat_epoch: int,
     *     role_epoch: int,
     *     app_grant_epoch: int
     *   },
     *   recovery: array{action: string, back_route: string},
     *   effects: array{
     *     write_requests: 0,
     *     intents_created: 0,
     *     drafts_created: 0,
     *     leases_acquired: 0,
     *     dispatches_sent: 0
     *   }
     * }
     */
    #[\NoDiscard]
    public static function buildRefusalEnvelope(
        DomainProblem $problem,
        array $versions,
        string $backRoute,
        string $recoveryAction = 'reauthorize_original_pair',
    ): array {
        return [
            'allowed' => false,
            'hidden' => true,
            'status' => $problem->httpStatus(),
            'error_code' => $problem->errorCode,
            'versions' => $versions,
            'recovery' => [
                'action' => $recoveryAction,
                'back_route' => $backRoute,
            ],
            'effects' => [
                'write_requests' => 0,
                'intents_created' => 0,
                'drafts_created' => 0,
                'leases_acquired' => 0,
                'dispatches_sent' => 0,
            ],
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function validateBrowserHeaders(array $headers, ?string $installationId): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n\0]/', $name) === 1 || preg_match('/[\r\n\0]/', $value) === 1) {
                throw self::forbidden('sibling.client_header_forbidden', 'Header names and values must not contain control characters.');
            }
            $lower = strtolower($name);
            if (in_array($lower, self::FORBIDDEN_CLIENT_HEADERS, true)) {
                throw self::forbidden('sibling.client_header_forbidden', sprintf('Browser callers must not supply header "%s".', $name));
            }
            if (array_key_exists($lower, $normalized)) {
                throw self::forbidden('sibling.duplicate_header_forbidden', sprintf('Duplicate case-insensitive header "%s" is forbidden.', $lower));
            }
            $normalized[$lower] = $value;
        }

        $origin = trim($normalized['origin'] ?? '');
        if ($origin === '' || $origin === 'null' || $origin === '*' || ! $this->isOriginAllowed($origin)) {
            throw self::forbidden('sibling.origin_forbidden', 'Request Origin is missing or not in the installation allowlist.');
        }

        $hasHost = array_key_exists('host', $normalized);
        if ($this->requireHostHeader && ! $hasHost) {
            throw self::forbidden('sibling.host_mismatch', 'Request Host header is required and must match the installation Origin.');
        }
        if ($hasHost && ! self::hostMatchesOrigin($normalized['host'], $origin)) {
            throw self::forbidden('sibling.host_mismatch', 'Request Host header does not match the validated installation Origin.');
        }

        $this->assertInstallationBinding($installationId);

        if (($normalized['sec-fetch-site'] ?? '') !== 'same-origin') {
            throw self::forbidden('sibling.fetch_metadata_denied', 'Request Sec-Fetch-Site must be strictly "same-origin".');
        }

        return $normalized;
    }

    private function validatePathAndMethod(string $method, string $path, ?string $requestedAction): void
    {
        if (
            $path === ''
            || ! str_starts_with($path, '/')
            || str_contains($path, '..')
            || str_contains($path, '//')
            || str_contains($path, '\\')
            || str_contains($path, '?')
            || str_contains($path, '#')
            || preg_match('/[\r\n\0]/', $path) === 1
            || preg_match('/%2e|%2f|%5c|%252e|%252f|%255c|%00/i', $path) === 1
        ) {
            throw self::forbidden('sibling.route_forbidden', 'Invalid or smuggled sibling gateway path.');
        }

        if ($path === '/mcp/v1' || $path === '/mcp' || str_starts_with($path, '/mcp/') || str_ends_with($path, '/mcp')) {
            throw self::forbidden('sibling.f3_mcp_forbidden', 'MCP endpoints are outside the F3 draft-write contract.');
        }

        if (preg_match(self::LEGACY_WRITE_PATH_REGEX, $path) === 1) {
            throw self::forbidden(
                'sibling.f3_legacy_route_forbidden',
                'Legacy sibling invoice route cannot execute F3 v2 draft creation.',
            );
        }

        if ($requestedAction === 'confirmInvoice' && preg_match(self::DRAFT_V2_PATH_REGEX, $path) !== 1) {
            throw self::forbidden(
                'sibling.f3_target_profile_forbidden',
                'confirmInvoice is forbidden outside the dedicated F3 draft-v2 route.',
            );
        }

        if (strtoupper(trim($method)) !== 'POST') {
            throw self::forbidden('sibling.f3_method_forbidden', sprintf('HTTP method "%s" is not permitted for F3 draft creation.', strtoupper(trim($method))));
        }

        if (self::matchOperation($method, $path) === null) {
            throw self::forbidden('sibling.f3_target_profile_forbidden', sprintf('Route "%s %s" is not registered as an F3 write operation.', $method, $path));
        }
    }

    /**
     * @param list<string> $visibleDirectionIds
     * @return array{
     *   canonical_body: string,
     *   basis_key_sha256: string,
     *   attempt_key: string,
     *   body_digest_sha256: string,
     *   snapshot_revision: int,
     *   leader_mode: 'command'|'event',
     *   delegation_ref: ?string
     * }
     */
    private function parseAndValidatePayload(
        string $rawBody,
        OperationContext $ctx,
        string $dealUuid,
        array $visibleDirectionIds,
        ?string $configuredLeaderMode,
    ): array {
        try {
            $canonicalBody = $this->canonicalizer->canonicalize($rawBody, true);
            /** @var mixed $payload */
            $payload = json_decode($canonicalBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            throw self::unprocessable('sibling.f3_invalid_payload', 'F3 request body must be strict RFC 8785 JSON without duplicate keys or floats.');
        }

        if (! is_array($payload) || ($payload['schemaVersion'] ?? null) !== '2.0') {
            throw self::unprocessable('sibling.f3_invalid_payload', 'F3 request requires schemaVersion "2.0".');
        }

        $basis = $payload['basis'] ?? null;
        $attempt = $payload['attempt'] ?? null;
        $document = $payload['document'] ?? null;
        $basisKeySha256 = $payload['basisKeySha256'] ?? null;
        if (! is_array($basis) || ! is_array($attempt) || ! is_array($document) || ! is_string($basisKeySha256)) {
            throw self::unprocessable('sibling.f3_invalid_payload', 'F3 request is missing basis, basisKeySha256, attempt, or document.');
        }

        if (! array_key_exists('sourceKind', $basis) || $basis['sourceKind'] !== 'commerce.invoice') {
            throw self::unprocessable('sibling.f3_invalid_payload', 'F3 draft creation supports sourceKind "commerce.invoice" only.');
        }
        if (! array_key_exists('targetKind', $basis) || $basis['targetKind'] !== 'commercial_invoice_draft') {
            throw self::unprocessable('sibling.f3_unapproved_target_kind', 'Only targetKind "commercial_invoice_draft" is permitted (UPD_503 forbidden).');
        }

        $activeCompanyId = $ctx->activeCompanyId === null ? '' : $ctx->activeCompanyId->value;
        if (
            ! hash_equals($ctx->accountId->value, (string) ($basis['accountId'] ?? ''))
            || ! hash_equals($activeCompanyId, (string) ($basis['companyId'] ?? ''))
        ) {
            throw self::forbidden('sibling.f3_company_mismatch', 'Payload basis account/company does not match the active context.');
        }

        $computedBasisKey = BasisLink::computeBasisKeySha256(
            installationId: (string) ($basis['installationId'] ?? ''),
            environment: (string) ($basis['environment'] ?? ''),
            accountId: (string) ($basis['accountId'] ?? ''),
            companyId: (string) ($basis['companyId'] ?? ''),
            tenantOrgId: (string) ($basis['tenantOrgId'] ?? ''),
            externalSystem: (string) ($basis['externalSystem'] ?? ''),
            sourceKind: 'commerce.invoice',
            sourceId: (string) ($basis['sourceId'] ?? ''),
            targetKind: 'commercial_invoice_draft',
            settlementPartId: (string) ($basis['settlementPartId'] ?? ''),
            canonicalizer: $this->canonicalizer,
        );
        if (preg_match(BasisLink::HEX64_PATTERN, $basisKeySha256) !== 1 || ! hash_equals($computedBasisKey, $basisKeySha256)) {
            throw self::unprocessable('sibling.f3_basis_key_mismatch', 'Payload basisKeySha256 does not match JCS(basis).');
        }

        if (($attempt['operation'] ?? null) !== self::OPERATION_CREATE_DRAFT) {
            throw self::unprocessable('sibling.f3_invalid_payload', 'Attempt operation must be "commerce.invoice.create_draft".');
        }

        $attemptKey = $attempt['attemptKey'] ?? null;
        $bodyDigestSha256 = $attempt['bodyDigestSha256'] ?? null;
        $snapshotRevision = $attempt['snapshotRevision'] ?? null;
        $leaderMode = $attempt['leaderMode'] ?? null;
        $delegationRefRaw = $attempt['delegationRef'] ?? null;

        if (
            ! is_string($attemptKey) || preg_match(BasisLink::HEX64_PATTERN, $attemptKey) !== 1
            || ! is_string($bodyDigestSha256) || preg_match(BasisLink::HEX64_PATTERN, $bodyDigestSha256) !== 1
            || ! is_int($snapshotRevision) || $snapshotRevision < 1
        ) {
            throw self::unprocessable('sibling.f3_invalid_payload', 'Invalid attemptKey (k4), bodyDigestSha256 (h4), or snapshotRevision.');
        }

        if ($leaderMode !== 'command' && $leaderMode !== 'event') {
            throw self::forbidden('sibling.f3_mode_unspecified', 'Explicit leaderMode ("command" or "event") must be fixed before F3 write.');
        }
        if ($configuredLeaderMode !== null && $configuredLeaderMode !== $leaderMode) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.f3_mode_mismatch',
                detail: sprintf('Requested leaderMode "%s" conflicts with locked mode "%s".', $leaderMode, $configuredLeaderMode),
                httpStatusOverride: 409,
            );
        }

        $delegationRef = is_string($delegationRefRaw) && trim($delegationRefRaw) !== '' ? trim($delegationRefRaw) : null;
        if ($delegationRefRaw !== null && $delegationRef === null) {
            throw self::unprocessable('sibling.f3_invalid_payload', 'delegationRef must be null or a non-empty string.');
        }

        $computedH4 = hash('sha256', $this->canonicalizer->canonicalizeValue($document, true));
        if (! hash_equals($computedH4, $bodyDigestSha256)) {
            throw self::unprocessable('sibling.f3_body_digest_mismatch', 'Attempt bodyDigestSha256 (h4) does not match JCS(document).');
        }

        if (! hash_equals($dealUuid, (string) ($document['dealId'] ?? ''))) {
            throw self::unprocessable('sibling.f3_deal_mismatch', 'Document dealId does not match route dealUuid.');
        }

        $directionId = (string) ($document['directionId'] ?? '');
        if ($directionId === '' || (! in_array('*', $visibleDirectionIds, true) && ! in_array($directionId, $visibleDirectionIds, true))) {
            throw self::forbidden('sibling.f3_direction_forbidden', 'Active role does not have access to document directionId.');
        }

        return [
            'canonical_body' => $canonicalBody,
            'basis_key_sha256' => $basisKeySha256,
            'attempt_key' => $attemptKey,
            'body_digest_sha256' => $bodyDigestSha256,
            'snapshot_revision' => $snapshotRevision,
            'leader_mode' => $leaderMode,
            'delegation_ref' => $delegationRef,
        ];
    }

    /**
     * @param array<string, mixed> $expectedBinding
     */
    private function assertExactBinding(mixed $actual, array $expectedBinding): void
    {
        if (! is_array($actual) || array_is_list($actual)) {
            throw self::forbidden('sibling.f3_binding_mismatch', 'Confirmation token is missing request_binding.');
        }

        $actualKeys = array_map(strval(...), array_keys($actual));
        sort($actualKeys);
        $expectedKeys = self::REQUIRED_BINDING_KEYS;
        sort($expectedKeys);
        if ($actualKeys !== $expectedKeys) {
            throw self::forbidden('sibling.f3_binding_mismatch', 'Confirmation request_binding keys do not match F3 contract.');
        }

        foreach ($expectedBinding as $key => $expectedValue) {
            $actualValue = $actual[$key] ?? null;
            if ($expectedValue === null) {
                if ($actualValue !== null) {
                    throw self::forbidden('sibling.f3_binding_mismatch', sprintf('Confirmation binding field "%s" mismatch.', $key));
                }
                continue;
            }
            if (is_int($expectedValue)) {
                if (! is_int($actualValue) || $actualValue !== $expectedValue) {
                    throw self::forbidden('sibling.f3_binding_mismatch', sprintf('Confirmation binding field "%s" mismatch.', $key));
                }
                continue;
            }
            if (! is_string($actualValue) || ! hash_equals($expectedValue, $actualValue)) {
                throw self::forbidden('sibling.f3_binding_mismatch', sprintf('Confirmation binding field "%s" mismatch.', $key));
            }
        }
    }

    private function assertInstallationBinding(?string $installationId): void
    {
        if ($this->expectedInstallationId === null) {
            if ($installationId !== null) {
                throw self::forbidden('sibling.installation_binding_mismatch', 'Unexpected installation binding supplied.');
            }
            return;
        }
        $expected = trim($this->expectedInstallationId);
        $actual = $installationId !== null ? trim($installationId) : '';
        if ($expected === '' || $actual === '' || ! hash_equals($expected, $actual)) {
            throw self::forbidden('sibling.installation_binding_mismatch', 'Request installation binding does not match this CRM installation.');
        }
    }

    private static function hostMatchesOrigin(string $rawHost, string $origin): bool
    {
        $host = strtolower(trim($rawHost));
        $parsed = parse_url($origin);
        if ($host === '' || ! is_array($parsed) || ! isset($parsed['scheme'], $parsed['host'])) {
            return false;
        }
        $scheme = strtolower($parsed['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return false;
        }
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $originPort = $parsed['port'] ?? $defaultPort;
        $expected = $originPort === $defaultPort ? strtolower($parsed['host']) : strtolower($parsed['host']).':'.$originPort;
        $normalizedHost = str_ends_with($host, ':'.$defaultPort) ? substr($host, 0, -(strlen((string) $defaultPort) + 1)) : $host;

        return hash_equals($expected, $normalizedHost);
    }

    private function isOriginAllowed(string $origin): bool
    {
        foreach ($this->allowedOrigins as $allowed) {
            $trimmed = trim($allowed);
            if ($trimmed !== '' && $trimmed !== 'null' && $trimmed !== '*' && hash_equals($trimmed, $origin)) {
                return true;
            }
        }

        return false;
    }

    private static function forbidden(string $code, string $detail): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Authorization, $code, $detail, httpStatusOverride: 403);
    }

    private static function unprocessable(string $code, string $detail): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Validation, $code, $detail, httpStatusOverride: 422);
    }
}
