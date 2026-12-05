<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure;

use Closure;
use DomainException;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use SensitiveParameter;
use SodiumException;
use Throwable;
use Uri\Rfc3986\Uri;

/**
 * Phase `Tx0` MCP transport guard and triple-credential scope authenticator (`ADR-N09`, `S04`, `S11`):
 * 1) Enforces `transactionLevel() === 0` (`S04`) before any Wire I/O or JSON business argument parsing.
 * 2) DNS Rebinding Guard via PHP 8.6 `Uri\Rfc3986\Uri` against configured origin allowlist (`403 mcp.origin_forbidden`).
 * 3) OAuth 2.1 Section 5 query-string `access_token` prohibition (`401 invalid_request`).
 * 4) Triple credential contour:
 *    - `FlexCrm-Assertion` (N-1 alias `X-Flex-Assertion`) `<payloadB64>.<sigB64>` verified via `sodium_crypto_sign_verify_detached()`
 *    - `Authorization: Bearer fpat_v1_*` verified via signed Wire RPC `POST /internal/v1/identity/tokens/verify-pat` (`rev_epoch`)
 *    - External OAuth 2.1 Bearer JWT (RFC 8707 `aud`/`resource === 'https://ai.flexcrm.ru/mcp'`, Zero Token Passthrough + RFC 9728 Step-Up `WWW-Authenticate`)
 * 5) Reads 4 epochs from Redis Cluster `{authz:<account_id>}` (`pol`, `rev:{actor}`, `rol:{actor}`, `seat:{actor}`)
 *    and `EntitlementSnapshot v2` from `{ent:<accountId>}`, computes `BLAKE2b-256` `host_scope_hash`, and builds `FlexMcpScopeContext`.
 */
final readonly class FlexMcpScopeAuthenticator
{
    public const string CANONICAL_RESOURCE_URI = 'https://ai.flexcrm.ru/mcp';
    public const string RESOURCE_METADATA_URI = 'https://ai.flexcrm.ru/.well-known/oauth-protected-resource';
    public const string PAT_VERIFY_WIRE_PATH = '/internal/v1/identity/tokens/verify-pat';

    public const string HEADER_ASSERTION = 'FlexCrm-Assertion';
    public const string HEADER_ASSERTION_LEGACY = 'X-Flex-Assertion';

    /** @var list<string> */
    private array $normalizedAllowedOrigins;

    /**
     * @param list<string> $allowedOrigins
     * @param string|array<string, string> $centralEd25519PublicKeys Raw 32-byte or base64/hex Ed25519 public key(s) of `apps/central`
     * @param string|array<string, string> $oauthEd25519PublicKeys   Raw 32-byte or base64/hex Ed25519 public key(s) of OAuth 2.1 AS
     * @param ?Closure(string, string): array{pol: int, rev: int, rol: int, seat: int} $redisAuthzEpochReader Reads `{authz:<account_id>}` (`pol`, `rev:{actor}`, `rol:{actor}`, `seat:{actor}`). A bound reader must return all four integer epochs; a missing key fails closed.
     * @param ?Closure(string): ?array<string, mixed> $redisEntitlementSnapshotReader Reads `{ent:<accountId>}` `EntitlementSnapshot v2`
     * @param ?Closure(string, string): array<string, mixed> $patWireVerifier Invokes `POST /internal/v1/identity/tokens/verify-pat` on `apps/central`
     * @param ?Closure(): int $transactionLevelProbe Returns active DB transaction level (`0` required by `S04`)
     * @param ?Closure(): int $clockUnix Returns current UNIX timestamp in seconds
     */
    public function __construct(
        array $allowedOrigins,
        #[SensitiveParameter]
        private string|array $centralEd25519PublicKeys = [],
        #[SensitiveParameter]
        private string|array $oauthEd25519PublicKeys = [],
        private ?Closure $redisAuthzEpochReader = null,
        private ?Closure $redisEntitlementSnapshotReader = null,
        private ?Closure $patWireVerifier = null,
        private ?Closure $transactionLevelProbe = null,
        private ?Closure $clockUnix = null,
        private string $resourceUri = self::CANONICAL_RESOURCE_URI,
        private string $resourceMetadataUri = self::RESOURCE_METADATA_URI,
        private string $defaultRequiredOAuthScope = 'mcp:tools',
        private bool $requireOriginOnBearer = false,
    ) {
        $origins = [];
        foreach ($allowedOrigins as $origin) {
            $origins[] = self::canonicalizeOriginUri($origin);
        }
        $this->normalizedAllowedOrigins = array_values(array_unique($origins));
    }

    /**
     * Executes full `Tx0` transport + credential authentication BEFORE `json_decode()` of tool arguments.
     *
     * @param array<string, string|list<string>|null> $headers
     */
    #[\NoDiscard]
    public function authenticate(
        string $requestUri,
        array $headers,
        ?string $requiredOAuthScope = null,
    ): FlexMcpScopeContext {
        $this->assertZeroTransactionLevel();

        $normalizedHeaders = self::normalizeHeaders($headers);

        // 1. DNS Rebinding Guard via PHP 8.6 Uri\Rfc3986\Uri
        $hasOriginHeader = array_key_exists('origin', $normalizedHeaders);
        $originHeader = $normalizedHeaders['origin'] ?? null;
        if ($hasOriginHeader) {
            if ($originHeader === null || $originHeader === '') {
                $this->throwOriginForbidden('Empty Origin header is forbidden.');
            }
            $this->assertAllowedOrigin($originHeader);
        }

        // 2. OAuth 2.1 Section 5: forbid `access_token` in URI query string
        $this->assertNoAccessTokenInQueryString($requestUri);

        $nowUnix = $this->clockUnix !== null ? ($this->clockUnix)() : time();

        // 3. Triple credential contour
        $assertionHeader = $normalizedHeaders[strtolower(self::HEADER_ASSERTION)]
            ?? $normalizedHeaders[strtolower(self::HEADER_ASSERTION_LEGACY)]
            ?? null;
        $authorizationHeader = $normalizedHeaders['authorization'] ?? null;

        if ($assertionHeader !== null && $assertionHeader !== '') {
            $verified = $this->verifyEd25519Assertion($assertionHeader, $nowUnix);
        } elseif ($authorizationHeader !== null && $authorizationHeader !== '') {
            if ($this->requireOriginOnBearer && ! $hasOriginHeader) {
                $this->throwOriginForbidden('Origin header is required for external Bearer requests.');
            }
            $bearerToken = $this->extractBearerToken($authorizationHeader);
            if (str_starts_with($bearerToken, 'fpat_v1_')) {
                $verified = $this->verifyTenantPat($bearerToken);
            } else {
                $verified = $this->verifyOAuth21Jwt(
                    $bearerToken,
                    $nowUnix,
                    $requiredOAuthScope ?? $this->defaultRequiredOAuthScope,
                );
            }
        } else {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.unauthenticated',
                detail: 'Missing MCP credentials (FlexCrm-Assertion, Tenant PAT, or OAuth 2.1 Bearer token).',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_request'),
                ],
                httpStatusOverride: 401,
            );
        }

        return $this->assembleScopeContext($verified, $normalizedHeaders);
    }

    #[\NoDiscard]
    public function buildWwwAuthenticateHeader(?string $error = null, ?string $neededScope = null): string
    {
        $parts = [];
        if ($error !== null && $error !== '') {
            $parts[] = sprintf('error="%s"', addcslashes($error, '"\\'));
        }
        if ($neededScope !== null && $neededScope !== '') {
            $parts[] = sprintf('scope="%s"', addcslashes($neededScope, '"\\'));
        }
        $parts[] = sprintf('resource_metadata="%s"', addcslashes($this->resourceMetadataUri, '"\\'));

        return 'Bearer '.implode(', ', $parts);
    }

    /**
     * Reads live `{authz:<account_id>}` epochs from Redis Cluster (`pol`, `rev:{actor}`, `rol:{actor}`, `seat:{actor}`).
     *
     * @return array{pol: int, rev: int, rol: int, seat: int, hash_tag: string}
     */
    #[\NoDiscard]
    public function readLiveAuthzEpochs(string $accountId, string $actorId, ?FlexMcpScopeContext $fallback = null): array
    {
        $hashTag = sprintf('{authz:%s}', $accountId);
        if ($this->redisAuthzEpochReader === null) {
            return [
                'pol' => $fallback?->policyEpoch ?? 1,
                'rev' => $fallback?->revocationEpoch ?? 1,
                'rol' => $fallback?->roleEpoch ?? 1,
                'seat' => $fallback?->appSeatEpoch ?? 1,
                'hash_tag' => $hashTag,
            ];
        }

        $raw = ($this->redisAuthzEpochReader)($accountId, $actorId);

        return [
            'pol' => self::requireLiveEpoch($raw, 'pol'),
            'rev' => self::requireLiveEpoch($raw, 'rev'),
            'rol' => self::requireLiveEpoch($raw, 'rol'),
            'seat' => self::requireLiveEpoch($raw, 'seat'),
            'hash_tag' => $hashTag,
        ];
    }

    /**
     * @param array<string, mixed> $epochs
     */
    private static function requireLiveEpoch(array $epochs, string $key): int
    {
        $value = $epochs[$key] ?? null;
        if (! is_int($value)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'mcp.scope_epoch_stale',
                detail: 'Live {authz:<account_id>} epoch proof is incomplete; refusing to reuse the caller epoch.',
                context: ['missing_epoch' => $key],
                httpStatusOverride: 409,
            );
        }

        return $value;
    }

    private function assertZeroTransactionLevel(): void
    {
        if ($this->transactionLevelProbe !== null && ($this->transactionLevelProbe)() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'mcp.tx0_boundary_violation',
                detail: 'S04 Violation: FlexMcpScopeAuthenticator must run outside any PostgreSQL transaction (transactionLevel === 0).',
                httpStatusOverride: 500,
            );
        }
    }

    private function assertAllowedOrigin(string $originHeader): void
    {
        try {
            $canonical = self::canonicalizeOriginUri($originHeader);
        } catch (DomainProblem $problem) {
            throw $problem;
        } catch (Throwable $exception) {
            $this->throwOriginForbidden('Malformed Origin header.', $exception);
        }

        if (! in_array($canonical, $this->normalizedAllowedOrigins, true)) {
            $this->throwOriginForbidden(sprintf('Origin "%s" is not in the MCP trusted allowlist.', $canonical));
        }
    }

    private function assertNoAccessTokenInQueryString(string $requestUri): void
    {
        $candidate = str_starts_with($requestUri, 'http://') || str_starts_with($requestUri, 'https://')
            ? $requestUri
            : 'https://ai.flexcrm.ru/'.ltrim($requestUri, '/');

        try {
            $parsed = new Uri($candidate);
            $query = $parsed->getQuery();
        } catch (Throwable) {
            $qPos = strpos($requestUri, '?');
            $query = $qPos !== false ? substr($requestUri, $qPos + 1) : null;
        }

        if ($query === null || $query === '') {
            return;
        }

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $eqPos = strpos($pair, '=');
            $rawKey = $eqPos !== false ? substr($pair, 0, $eqPos) : $pair;
            if (strtolower(rawurldecode($rawKey)) === 'access_token') {
                throw new DomainProblem(
                    category: ProblemCategory::Authentication,
                    errorCode: 'mcp.invalid_request',
                    detail: 'OAuth 2.1 Section 5 forbids transmitting access_token in the URI query string.',
                    context: [
                        'oauth_error' => 'invalid_request',
                        'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_request'),
                    ],
                    httpStatusOverride: 401,
                    legacyCode: 'invalid_request',
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyEd25519Assertion(#[SensitiveParameter] string $assertion, int $nowUnix): array
    {
        $parts = explode('.', $assertion);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_assertion',
                detail: 'FlexCrm-Assertion must have format <payloadB64>.<sigB64>.',
                httpStatusOverride: 401,
            );
        }

        [$payloadB64, $sigB64] = $parts;
        $payloadJson = self::decodeBase64Url($payloadB64, 'mcp.invalid_assertion');
        $signature = self::decodeBase64Url($sigB64, 'mcp.invalid_assertion');

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_assertion',
                detail: 'Ed25519 assertion signature must be 64 bytes.',
                httpStatusOverride: 401,
            );
        }

        $claims = StrictJsonLexicalGuard::decodeStrictObject($payloadJson);
        $kid = isset($claims['kid']) && is_string($claims['kid']) ? $claims['kid'] : null;

        if (! $this->verifyDetachedAnyKey($signature, $payloadB64, $this->centralEd25519PublicKeys, $kid)
            && ! $this->verifyDetachedAnyKey($signature, $payloadJson, $this->centralEd25519PublicKeys, $kid)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_assertion_signature',
                detail: 'FlexCrm-Assertion Ed25519 signature verification failed.',
                httpStatusOverride: 401,
            );
        }

        $exp = $claims['exp'] ?? null;
        if (! is_int($exp) || $exp <= $nowUnix) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.assertion_expired',
                detail: 'FlexCrm-Assertion has expired or lacks integer exp claim.',
                httpStatusOverride: 401,
            );
        }

        if (($claims['aud'] ?? null) !== $this->resourceUri) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_audience',
                detail: sprintf('FlexCrm-Assertion aud must strictly equal "%s".', $this->resourceUri),
                httpStatusOverride: 401,
            );
        }

        $claims['auth_transport'] = 'ed25519_assertion';

        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyTenantPat(#[SensitiveParameter] string $patToken): array
    {
        if (preg_match('/\Afpat_v1_[A-Za-z0-9_-]{16,256}\z/', $patToken) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_pat_format',
                detail: 'Malformed fpat_v1_* Personal Access Token.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }

        // Enforce S04: external Wire RPC strictly outside any DB transaction
        $this->assertZeroTransactionLevel();

        if ($this->patWireVerifier === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'mcp.pat_verifier_unavailable',
                detail: 'Central Identity Wire PAT verifier is not configured.',
                httpStatusOverride: 503,
            );
        }

        $result = ($this->patWireVerifier)(self::PAT_VERIFY_WIRE_PATH, $patToken);
        if (($result['valid'] ?? true) !== true || ($result['revoked'] ?? false) === true) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.pat_revoked',
                detail: 'Tenant Personal Access Token is invalid or revoked.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }

        $result['auth_transport'] = 'tenant_pat';

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyOAuth21Jwt(
        #[SensitiveParameter] string $jwt,
        int $nowUnix,
        string $requiredScope,
    ): array {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_access_token',
                detail: 'Malformed OAuth 2.1 Bearer JWT.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $headerJson = self::decodeBase64Url($headerB64, 'mcp.invalid_access_token');
        $payloadJson = self::decodeBase64Url($payloadB64, 'mcp.invalid_access_token');
        $signature = self::decodeBase64Url($sigB64, 'mcp.invalid_access_token');

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_access_token',
                detail: 'OAuth 2.1 JWT EdDSA signature must be 64 bytes.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }

        $header = StrictJsonLexicalGuard::decodeStrictObject($headerJson);
        if (($header['alg'] ?? null) !== 'EdDSA') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_access_token',
                detail: 'OAuth 2.1 JWT alg must be EdDSA.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }

        $kid = isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : null;
        if (! $this->verifyDetachedAnyKey($signature, $headerB64.'.'.$payloadB64, $this->oauthEd25519PublicKeys, $kid)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_access_token',
                detail: 'OAuth 2.1 JWT signature verification failed.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }

        $claims = StrictJsonLexicalGuard::decodeStrictObject($payloadJson);

        $exp = $claims['exp'] ?? null;
        $nbf = $claims['nbf'] ?? null;
        if (! is_int($exp) || $exp <= $nowUnix || ($nbf !== null && (! is_int($nbf) || $nbf > $nowUnix))) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.token_expired',
                detail: 'OAuth 2.1 JWT is expired or not yet valid.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }

        // RFC 8707 / Zero Token Passthrough: strict binding to https://ai.flexcrm.ru/mcp
        $aud = $claims['aud'] ?? null;
        $resource = $claims['resource'] ?? null;
        $audValid = $aud === $this->resourceUri;
        $resourceValid = $resource === $this->resourceUri;

        if (($aud !== null && ! $audValid) || ($resource !== null && ! $resourceValid) || (! $audValid && ! $resourceValid)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_audience',
                detail: sprintf(
                    'RFC 8707 / Zero Token Passthrough violation: token aud/resource must strictly equal "%s".',
                    $this->resourceUri,
                ),
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('insufficient_scope', $requiredScope),
                ],
                httpStatusOverride: 401,
            );
        }

        // RFC 9728 Step-Up Authorization Flow on insufficient scope
        $scopes = $this->extractTokenScopes($claims['scope'] ?? $claims['scp'] ?? []);
        if ($requiredScope !== '' && ! in_array($requiredScope, $scopes, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.insufficient_scope',
                detail: sprintf('OAuth 2.1 token is missing required scope "%s".', $requiredScope),
                context: [
                    'required_scope' => $requiredScope,
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('insufficient_scope', $requiredScope),
                ],
                httpStatusOverride: 403,
            );
        }

        $claims['auth_transport'] = 'oauth21_bearer';

        return $claims;
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, string> $normalizedHeaders
     */
    private function assembleScopeContext(array $claims, array $normalizedHeaders = []): FlexMcpScopeContext
    {
        $accountId = $this->requireNonEmptyString($claims, 'account_id', 'mcp.missing_identity_claim');
        $companyId = $this->requireNonEmptyString($claims, 'company_id', 'mcp.missing_identity_claim');
        $actorId = isset($claims['actor_id']) && is_string($claims['actor_id']) && $claims['actor_id'] !== ''
            ? $claims['actor_id']
            : $this->requireNonEmptyString($claims, 'sub', 'mcp.missing_identity_claim');
        $activeRoleId = $this->requireNonEmptyString($claims, 'active_role_id', 'mcp.missing_identity_claim');

        if (isset($claims['active_role_ids']) && is_array($claims['active_role_ids']) && count($claims['active_role_ids']) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.multiple_active_roles_forbidden',
                detail: 'SingleActiveRole (D3) requires strictly |active_roles| = 1.',
                httpStatusOverride: 403,
            );
        }

        $tenantDbName = isset($claims['tenant_db_name']) && is_string($claims['tenant_db_name']) && $claims['tenant_db_name'] !== ''
            ? $claims['tenant_db_name']
            : 'acc_'.substr(str_replace('-', '', strtolower($accountId)), 0, 16);

        // Read 4 live epochs from Redis Cluster {authz:<account_id>}
        $epochs = $this->readLiveAuthzEpochs($accountId, $actorId);
        $livePol = $epochs['pol'];
        $liveRev = $epochs['rev'];
        $liveRol = $epochs['rol'];
        $liveSeat = $epochs['seat'];

        $headerRev = self::parseOptionalEpochHeader($normalizedHeaders, 'flexcrm-revocation-epoch');
        $headerPol = self::parseOptionalEpochHeader($normalizedHeaders, 'flexcrm-policy-epoch');
        $headerRol = self::parseOptionalEpochHeader($normalizedHeaders, 'flexcrm-role-epoch');
        $headerSeat = self::parseOptionalEpochHeader($normalizedHeaders, 'flexcrm-app-seat-epoch');

        $rawClaimRev = $claims['rev_epoch'] ?? $claims['revocation_epoch'] ?? null;
        if ($rawClaimRev !== null && ! is_int($rawClaimRev)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.credential_revoked',
                detail: 'Credential rev_epoch must be an integer.',
                context: ['www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token')],
                httpStatusOverride: 401,
            );
        }
        if ($this->redisAuthzEpochReader !== null && ($rawClaimRev === null || $liveRev > $rawClaimRev)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.credential_revoked',
                detail: 'Credential rev_epoch is missing or superseded by live {authz:<account_id>} revocation epoch.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token'),
                ],
                httpStatusOverride: 401,
            );
        }
        if ($headerRev !== null && ($headerRev !== $rawClaimRev || $headerRev < $liveRev)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.credential_revoked',
                detail: 'FlexCrm-Revocation-Epoch header conflicts with credential rev_epoch or live revocation epoch.',
                context: ['www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_token')],
                httpStatusOverride: 401,
            );
        }

        $claimPol = self::extractCredentialEpoch($claims, 'policy_epoch');
        $claimRol = self::extractCredentialEpoch($claims, 'role_epoch');
        $claimSeat = self::extractCredentialEpoch($claims, 'app_seat_epoch');

        $expectedPol = $claimPol ?? 1;
        $expectedRol = $claimRol ?? 1;
        $expectedSeat = $claimSeat ?? 1;

        if ($this->redisAuthzEpochReader === null) {
            $livePol = $expectedPol;
            $liveRev = $rawClaimRev ?? $liveRev;
            $liveRol = $expectedRol;
            $liveSeat = $expectedSeat;
        }

        if (self::hasEpochConflictOrStaleness($livePol, $expectedPol, $headerPol)
            || self::hasEpochConflictOrStaleness($liveRol, $expectedRol, $headerRol)
            || self::hasEpochConflictOrStaleness($liveSeat, $expectedSeat, $headerSeat)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'mcp.scope_epoch_stale',
                detail: 'Credential/request authorization epochs (pol/rol/seat) are superseded or conflicted.',
                context: [
                    'provided_epochs' => [
                        'pol' => $expectedPol,
                        'rev' => $rawClaimRev,
                        'rol' => $expectedRol,
                        'seat' => $expectedSeat,
                    ],
                ],
                httpStatusOverride: 409,
            );
        }

        // Read EntitlementSnapshot v2 from {ent:<accountId>} (< 0.3 ms); fail-closed (no claim fallback when snapshot present)
        $snapshot = $this->redisEntitlementSnapshotReader !== null
            ? ($this->redisEntitlementSnapshotReader)($accountId)
            : null;

        if (is_array($snapshot)) {
            $slots = self::extractStringList($snapshot['slots'] ?? []);
            $features = self::extractStringList($snapshot['features'] ?? []);
            $rawSnapshotSeats = $snapshot['user_app_seats'] ?? [];
            if (is_array($rawSnapshotSeats) && ! array_is_list($rawSnapshotSeats)) {
                $rawSnapshotSeats = $rawSnapshotSeats[$actorId] ?? [];
            }
            $userSeats = self::extractStringList($rawSnapshotSeats);
            $tariffSnapshotId = isset($snapshot['snapshot_id']) && is_string($snapshot['snapshot_id']) && $snapshot['snapshot_id'] !== ''
                ? $snapshot['snapshot_id']
                : 'snap_empty';
            $tariffStatus = isset($snapshot['status']) && is_string($snapshot['status']) && $snapshot['status'] !== ''
                ? $snapshot['status']
                : 'active';
        } else {
            $slots = self::extractStringList($claims['account_tariff_slots'] ?? $claims['tariff_slots'] ?? []);
            $features = self::extractStringList($claims['account_tariff_features'] ?? $claims['tariff_features'] ?? []);
            $userSeats = self::extractStringList($claims['user_app_seats'] ?? []);
            $tariffSnapshotId = isset($claims['tariff_snapshot_id']) && is_string($claims['tariff_snapshot_id']) && $claims['tariff_snapshot_id'] !== ''
                ? $claims['tariff_snapshot_id']
                : 'snap_default';
            $tariffStatus = isset($claims['account_tariff_status']) && is_string($claims['account_tariff_status']) && $claims['account_tariff_status'] !== ''
                ? $claims['account_tariff_status']
                : 'active';
        }

        $capabilities = self::extractStringList($claims['active_role_capabilities'] ?? []);
        $allowlist = array_key_exists('agent_allowlist', $claims) && $claims['agent_allowlist'] !== null
            ? self::extractStringList($claims['agent_allowlist'])
            : (array_key_exists('tool_allowlist', $claims) && $claims['tool_allowlist'] !== null
                ? self::extractStringList($claims['tool_allowlist'])
                : null);

        $agentRunId = isset($claims['agent_run_id']) && is_string($claims['agent_run_id']) && $claims['agent_run_id'] !== ''
            ? $claims['agent_run_id']
            : null;
        $runTaintLevel = isset($claims['run_taint_level']) && is_string($claims['run_taint_level']) && $claims['run_taint_level'] !== ''
            ? $claims['run_taint_level']
            : 'TRUSTED_ACTOR';
        $authTransport = is_string($claims['auth_transport'] ?? null) ? $claims['auth_transport'] : 'oauth21_bearer';

        $hostScopeHash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $activeRoleId,
            userAppSeats: $userSeats,
            tariffSnapshotId: $tariffSnapshotId,
            policyEpoch: $livePol,
            roleEpoch: $liveRol,
            appSeatEpoch: $liveSeat,
        );

        foreach ([
            $claims['host_scope_hash'] ?? null,
            $normalizedHeaders['flexcrm-host-scope-hash'] ?? null,
        ] as $providedHash) {
            if ($providedHash !== null && (! is_string($providedHash) || $providedHash === '' || ! hash_equals($hostScopeHash, $providedHash))) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'mcp.scope_epoch_stale',
                    detail: 'Provided host_scope_hash does not match live computed hostScopeHash.',
                    context: [
                        'live_host_scope_hash' => $hostScopeHash,
                    ],
                    httpStatusOverride: 409,
                );
            }
        }

        $resourceRef = self::extractOptionalNonEmptyString($claims, ['resource_ref', 'tenant_resource_ref']);
        $incarnation = self::extractOptionalNonEmptyString($claims, ['incarnation', 'tenant_incarnation']);
        $recoveryGeneration = self::extractOptionalNonEmptyString($claims, ['recovery_generation', 'tenant_recovery_generation']);

        try {
            return new FlexMcpScopeContext(
                accountId: $accountId,
                tenantDbName: $tenantDbName,
                companyId: $companyId,
                actorId: $actorId,
                activeRoleId: $activeRoleId,
                accountTariffSlots: $slots,
                accountTariffFeatures: $features,
                userAppSeats: $userSeats,
                activeRoleCapabilities: $capabilities,
                agentAllowlist: $allowlist,
                revocationEpoch: $liveRev,
                policyEpoch: $livePol,
                roleEpoch: $liveRol,
                appSeatEpoch: $liveSeat,
                tariffSnapshotId: $tariffSnapshotId,
                hostScopeHash: $hostScopeHash,
                authTransport: $authTransport,
                agentRunId: $agentRunId,
                runTaintLevel: $runTaintLevel,
                accountTariffStatus: $tariffStatus,
                resourceRef: $resourceRef,
                incarnation: $incarnation,
                recoveryGeneration: $recoveryGeneration,
            );
        } catch (DomainException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.wildcard_capability_forbidden',
                detail: $exception->getMessage(),
                httpStatusOverride: 403,
                previous: $exception,
            );
        }
    }

    private function extractBearerToken(#[SensitiveParameter] string $authorizationHeader): string
    {
        if (strlen($authorizationHeader) > 32_768
            || preg_match('/\ABearer\s+([^\s]+)\z/i', $authorizationHeader, $matches) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.invalid_authorization_header',
                detail: 'Authorization header must use Bearer scheme.',
                context: [
                    'www_authenticate' => $this->buildWwwAuthenticateHeader('invalid_request'),
                ],
                httpStatusOverride: 401,
            );
        }

        return $matches[1];
    }

    /**
     * @param string|array<string, string> $keyMaterial
     */
    private function verifyDetachedAnyKey(
        string $signature,
        string $message,
        #[SensitiveParameter] string|array $keyMaterial,
        ?string $kid,
    ): bool {
        $candidates = [];
        if (is_string($keyMaterial) && $keyMaterial !== '') {
            $candidates[] = $keyMaterial;
        } elseif (is_array($keyMaterial)) {
            if ($kid !== null && isset($keyMaterial[$kid])) {
                $candidates[] = $keyMaterial[$kid];
            } else {
                $candidates = array_values($keyMaterial);
            }
        }

        foreach ($candidates as $rawKey) {
            $pubKey = self::normalizeEd25519PublicKey($rawKey);
            if ($pubKey === null) {
                continue;
            }
            try {
                if (sodium_crypto_sign_verify_detached($signature, $message, $pubKey)) {
                    return true;
                }
            } catch (SodiumException) {
                continue;
            }
        }

        return false;
    }

    private static function normalizeEd25519PublicKey(#[SensitiveParameter] string $key): ?string
    {
        if (strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $key;
        }
        if (strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES * 2 && ctype_xdigit($key)) {
            $bin = hex2bin($key);

            return is_string($bin) && strlen($bin) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $bin : null;
        }

        $decoded = base64_decode(strtr($key, '-_', '+/'), true);

        return is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $decoded : null;
    }

    private static function decodeBase64Url(string $encoded, string $errorCode): string
    {
        if (str_contains($encoded, '=')) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: $errorCode,
                detail: 'Unpadded base64url encoding is required.',
                httpStatusOverride: 401,
            );
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if (! is_string($decoded) || rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $encoded) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: $errorCode,
                detail: 'Invalid base64url segment.',
                httpStatusOverride: 401,
            );
        }

        return $decoded;
    }

    /**
     * Parses `Origin` strictly via PHP 8.6 `Uri\Rfc3986\Uri`.
     */
    private static function canonicalizeOriginUri(string $origin): string
    {
        $uri = new Uri($origin);
        $scheme = $uri->getScheme();
        $host = $uri->getHost();
        $port = $uri->getPort();
        $path = $uri->getPath();

        if ($scheme === null || ! in_array(strtolower($scheme), ['https', 'http'], true)
            || $host === null || $host === ''
            || $uri->getUserInfo() !== null
            || $uri->getQuery() !== null
            || $uri->getFragment() !== null
            || ($path !== '' && $path !== '/')) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.origin_forbidden',
                detail: 'Origin header failed RFC 3986 origin structure validation.',
                httpStatusOverride: 403,
            );
        }

        $lowerScheme = strtolower($scheme);
        $lowerHost = strtolower($host);
        $isDefaultPort = ($lowerScheme === 'https' && $port === 443) || ($lowerScheme === 'http' && $port === 80);

        return $port !== null && ! $isDefaultPort
            ? sprintf('%s://%s:%d', $lowerScheme, $lowerHost, $port)
            : sprintf('%s://%s', $lowerScheme, $lowerHost);
    }

    private function throwOriginForbidden(string $detail, ?Throwable $previous = null): never
    {
        throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'mcp.origin_forbidden',
            detail: $detail,
            httpStatusOverride: 403,
            previous: $previous,
        );
    }

    /**
     * @return list<string>
     */
    private function extractTokenScopes(mixed $raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw, " \n\r\t\v");
            if ($trimmed === '') {
                return [];
            }
            $parts = preg_split('/\s+/', $trimmed) ?: [];

            return array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
        }

        return self::extractStringList($raw);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function requireNonEmptyString(array $claims, string $key, string $errorCode): string
    {
        $value = $claims[$key] ?? null;
        if (! is_string($value) || trim($value, " \n\r\t\v") === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: $errorCode,
                detail: sprintf('Missing required identity claim "%s".', $key),
                httpStatusOverride: 401,
            );
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function extractStringList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $entry) {
            if (is_string($entry) && $entry !== '') {
                $items[] = $entry;
            }
        }

        return $items;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function parseOptionalEpochHeader(array $headers, string $headerName): ?int
    {
        $raw = $headers[$headerName] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        if (preg_match('/\A[0-9]{1,10}\z/', $raw) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_epoch_header',
                detail: sprintf('Header "%s" must be a non-negative integer.', $headerName),
                httpStatusOverride: 400,
            );
        }

        return (int) $raw;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function extractCredentialEpoch(array $claims, string $claimKey): ?int
    {
        $rawClaim = $claims[$claimKey] ?? null;
        if ($rawClaim !== null && ! is_int($rawClaim)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'mcp.scope_epoch_stale',
                detail: sprintf('Claim "%s" must be an integer.', $claimKey),
                httpStatusOverride: 409,
            );
        }

        return $rawClaim;
    }

    private static function hasEpochConflictOrStaleness(int $liveEpoch, int $credentialEpoch, ?int $headerEpoch): bool
    {
        if ($liveEpoch !== $credentialEpoch) {
            return true;
        }

        return $headerEpoch !== null && ($headerEpoch !== $credentialEpoch || $headerEpoch !== $liveEpoch);
    }

    /**
     * @param array<string, string|list<string>|null> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            if (is_array($value)) {
                if (count($value) > 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'mcp.duplicate_header',
                        detail: sprintf('Duplicate HTTP header "%s" is forbidden.', $name),
                        httpStatusOverride: 400,
                    );
                }
                $first = $value[0] ?? null;
                if (is_string($first)) {
                    $normalized[$lower] = $first;
                }

                continue;
            }
            if (is_string($value)) {
                $normalized[$lower] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $claims
     * @param list<string> $keys
     */
    private static function extractOptionalNonEmptyString(array $claims, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $claims[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
