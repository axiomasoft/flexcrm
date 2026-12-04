<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\ExternalAppSecurityPolicyEvaluator;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;
use SensitiveParameter;

/**
 * OAuth 2.1 + PKCE (`S256`) + RFC 8707 Resource Indicators token issuer for `verified_partner`
 * and external applications bound to `mod.installed_apps.service_principal_id`.
 *
 * Strictly enforces:
 * - Mandatory PKCE `code_challenge_method = "S256"` (`plain` / absent -> `400 oauth.pkce_s256_required`).
 * - Mandatory RFC 8707 `resource` indicator matching `manifest_snapshot.external_runtime`.
 * - Narrow scope intersection `manifest.scopes ∩ actor_role_caps ∩ active_app_seat`.
 * - Zero Token Passthrough: issued token `sub` is strictly `service_principal_id` with zero CRM session tokens.
 */
final readonly class PartnerOAuth21PkceService
{
    public const string ISSUER = 'https://identity.flex1.ru';
    public const string TOKEN_TYP = 'at+jwt';
    public const int ACCESS_TOKEN_TTL_SECONDS = 900;

    private const array FORBIDDEN_PASSTHROUGH_KEYS = [
        'crm_session_token',
        'session_token',
        'session_id',
        'refresh_token',
        'cookie',
        'authorization',
    ];

    private string $secretKey;
    private string $publicKey;

    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        #[SensitiveParameter]
        string $ed25519SecretKey,
        private ExternalAppSecurityPolicyEvaluator $policyEvaluator = new ExternalAppSecurityPolicyEvaluator(),
        private string $kid = 'ed25519:partner-oauth-v1',
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {
        if (strlen($ed25519SecretKey) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $kp = sodium_crypto_sign_seed_keypair($ed25519SecretKey);
            $this->secretKey = sodium_crypto_sign_secretkey($kp);
            $this->publicKey = sodium_crypto_sign_publickey($kp);
        } elseif (strlen($ed25519SecretKey) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            $this->secretKey = $ed25519SecretKey;
            $this->publicKey = sodium_crypto_sign_publickey_from_secretkey($ed25519SecretKey);
        } else {
            throw new DomainProblem(
                category: ProblemCategory::Configuration,
                errorCode: 'oauth.invalid_signing_key',
                detail: 'PartnerOAuth21PkceService requires a 32-byte seed or 64-byte Ed25519 secret key.',
            );
        }
    }

    #[\NoDiscard]
    public static function generateForTesting(
        InstalledAppRepository $installedApps,
        ?ExternalAppSecurityPolicyEvaluator $policyEvaluator = null,
        ?Closure $clock = null,
    ): self {
        $kp = sodium_crypto_sign_keypair();

        return new self(
            installedApps: $installedApps,
            ed25519SecretKey: sodium_crypto_sign_secretkey($kp),
            policyEvaluator: $policyEvaluator ?? new ExternalAppSecurityPolicyEvaluator(),
            clock: $clock,
        );
    }

    /**
     * Computes RFC 7636 `S256` code challenge from a verifier (`BASE64URL(SHA256(verifier))`).
     */
    #[\NoDiscard]
    public static function computeS256Challenge(#[SensitiveParameter] string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    /**
     * Validates PKCE `S256`, RFC 8707 `resource`, active `AppSeat`, and `service_principal_id`,
     * and mints an Ed25519 OAuth 2.1 access token (`sub = service_principal_id`).
     *
     * @param list<string> $actorRoleCapabilities
     * @param list<string> $seatAllowedScopes
     * @param list<string> $requestedScopes
     * @param ?array<string, mixed> $controlPlaneDpaAttestation
     * @return array{
     *   access_token: string,
     *   token_type: string,
     *   expires_in: int,
     *   resource: string,
     *   service_principal_id: string,
     *   granted_scopes: list<string>,
     *   taint_mark: string,
     *   effective_hitl_policy: string,
     *   claims: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function issueScopedToken(
        OperationContext $ctx,
        string $appSlug,
        string $resource,
        string $codeChallenge,
        string $codeChallengeMethod,
        #[SensitiveParameter]
        string $codeVerifier,
        array $actorRoleCapabilities,
        bool $hasActiveAppSeat,
        array $seatAllowedScopes = [],
        array $requestedScopes = [],
        ?array $controlPlaneDpaAttestation = null,
    ): array {
        $this->assertValidPkceS256($codeChallengeMethod, $codeChallenge, $codeVerifier);

        $app = $this->installedApps->findBySlug($ctx->accountId->value, $appSlug);
        if ($app === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_installed',
                detail: sprintf('External app "%s" is not installed.', $appSlug),
                context: ['slug' => $appSlug],
            );
        }

        if ($app->deliveryTier !== 'external_app' || ! $app->lifecycleState->allowsRead()) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'oauth.app_unavailable',
                detail: sprintf('External app "%s" is not active for OAuth 2.1 token issuance.', $appSlug),
                httpStatusOverride: 403,
            );
        }

        $servicePrincipalId = $app->servicePrincipalId;
        if ($servicePrincipalId === null || trim($servicePrincipalId) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'oauth.service_principal_required',
                detail: sprintf('Installed app "%s" has no bound service_principal_id.', $appSlug),
                httpStatusOverride: 403,
            );
        }

        if (! $hasActiveAppSeat || ! $ctx->hasLicensedAppSlot($app->tariffSlot)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.app_seat_required',
                detail: sprintf('Actor does not hold an active personal AppSeat for "%s".', $app->tariffSlot),
                httpStatusOverride: 403,
            );
        }

        $registeredResource = $this->extractRegisteredResource($app);
        $normalizedResource = trim($resource);
        if ($normalizedResource === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'oauth.resource_indicator_required',
                detail: 'RFC 8707 resource indicator is mandatory.',
                httpStatusOverride: 400,
            );
        }

        if ($registeredResource === null || ! hash_equals($registeredResource, $normalizedResource)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'oauth.resource_indicator_mismatch',
                detail: 'RFC 8707 resource indicator does not match manifest_snapshot.external_runtime.',
                context: ['requested_resource' => $normalizedResource],
                httpStatusOverride: 403,
            );
        }

        $posture = $this->policyEvaluator->evaluate($app, $controlPlaneDpaAttestation);
        $grantedScopes = $this->intersectScopes(
            app: $app,
            actorRoleCapabilities: $actorRoleCapabilities,
            seatAllowedScopes: $seatAllowedScopes,
            requestedScopes: $requestedScopes,
        );

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $iat = $now->getTimestamp();
        $exp = $iat + self::ACCESS_TOKEN_TTL_SECONDS;
        $jti = UuidV7::generate();

        $claims = [
            'iss' => self::ISSUER,
            'sub' => $servicePrincipalId,
            'aud' => $normalizedResource,
            'jti' => $jti,
            'iat' => $iat,
            'exp' => $exp,
            'scope' => implode(' ', $grantedScopes),
            'cnf' => [
                'pkce_s256' => $codeChallenge,
            ],
            'act' => [
                'sub' => $ctx->actorUserId->value,
                'role_id' => $ctx->activeRoleId?->value,
            ],
            'flexcrm_partner' => [
                'account_id' => $ctx->accountId->value,
                'installed_app_id' => $app->id,
                'app_slug' => $app->slug,
                'service_principal_id' => $servicePrincipalId,
                'trust_tier' => $app->trustTier,
                'taint_mark' => $posture['taint_mark'],
                'effective_hitl_policy' => $posture['effective_hitl_policy'],
                'pii_policy' => $posture['pii_policy'],
                'granted_scopes' => $grantedScopes,
                'policy_epoch' => $ctx->policyEpoch,
            ],
        ];

        $this->assertZeroTokenPassthrough($claims);
        $token = $this->signJwt($claims);

        return [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TOKEN_TTL_SECONDS,
            'resource' => $normalizedResource,
            'service_principal_id' => $servicePrincipalId,
            'granted_scopes' => $grantedScopes,
            'taint_mark' => $posture['taint_mark'],
            'effective_hitl_policy' => $posture['effective_hitl_policy'],
            'claims' => $claims,
        ];
    }

    /**
     * Verifies an issued partner OAuth 2.1 access token (`EdDSA`, `iss`, RFC 8707 `aud`, `exp`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function verifyAccessToken(string $token, string $expectedResource, ?int $nowUnix = null): array
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw $this->unauthorized('oauth.token_malformed', 'Malformed partner OAuth 2.1 JWT.');
        }

        [$b64Header, $b64Payload, $b64Sig] = $segments;
        $rawHeader = $this->base64UrlDecode($b64Header);
        $rawPayload = $this->base64UrlDecode($b64Payload);
        $signature = $this->base64UrlDecode($b64Sig);

        if ($rawHeader === null || $rawPayload === null || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw $this->unauthorized('oauth.token_malformed', 'Invalid base64url encoding or Ed25519 signature.');
        }

        if (! sodium_crypto_sign_verify_detached($signature, $b64Header.'.'.$b64Payload, $this->publicKey)) {
            throw $this->unauthorized('oauth.invalid_signature', 'Partner OAuth 2.1 token signature verification failed.');
        }

        try {
            $canonicalHeader = $this->canonicalizer->canonicalize($rawHeader, true);
            $canonicalPayload = $this->canonicalizer->canonicalize($rawPayload, true);
            /** @var mixed $header */
            $header = json_decode($canonicalHeader, true, 32, JSON_THROW_ON_ERROR);
            /** @var mixed $claims */
            $claims = json_decode($canonicalPayload, true, 32, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            throw $this->unauthorized('oauth.token_malformed', 'Partner OAuth 2.1 token failed RFC 8785 validation.');
        }

        if (! is_array($header) || ! is_array($claims)) {
            throw $this->unauthorized('oauth.token_malformed', 'Partner OAuth 2.1 header and payload must be JSON objects.');
        }

        if (($header['alg'] ?? null) !== 'EdDSA' || ($header['typ'] ?? null) !== self::TOKEN_TYP) {
            throw $this->unauthorized('oauth.token_wrong_type', 'Unexpected token algorithm or typ.');
        }

        if (($claims['iss'] ?? null) !== self::ISSUER) {
            throw $this->unauthorized('oauth.token_wrong_issuer', 'Unexpected token issuer.');
        }

        if (($claims['aud'] ?? null) !== $expectedResource) {
            throw $this->unauthorized('oauth.resource_indicator_mismatch', 'RFC 8707 audience mismatch.');
        }

        $exp = $claims['exp'] ?? null;
        $current = $nowUnix ?? time();
        if (! is_int($exp) || $current >= $exp) {
            throw $this->unauthorized('oauth.token_expired', 'Partner OAuth 2.1 token expired.');
        }

        /** @var array<string, mixed> $claims */
        return $claims;
    }

    private function assertValidPkceS256(
        string $method,
        string $codeChallenge,
        #[SensitiveParameter]
        string $codeVerifier,
    ): void {
        if ($method !== 'S256') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'oauth.pkce_s256_required',
                detail: 'OAuth 2.1 strictly requires PKCE code_challenge_method = "S256" (plain or missing PKCE is forbidden).',
                httpStatusOverride: 400,
            );
        }

        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $codeChallenge) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'oauth.pkce_s256_required',
                detail: 'PKCE S256 code_challenge must be a 43-character base64url SHA-256 digest.',
                httpStatusOverride: 400,
            );
        }

        if (preg_match('/\A[A-Za-z0-9\-._~]{43,128}\z/', $codeVerifier) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'oauth.pkce_verification_failed',
                detail: 'PKCE code_verifier does not satisfy RFC 7636 character/length requirements.',
                httpStatusOverride: 400,
            );
        }

        $expectedChallenge = self::computeS256Challenge($codeVerifier);
        if (! hash_equals($expectedChallenge, $codeChallenge)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'oauth.pkce_verification_failed',
                detail: 'PKCE S256 code_verifier digest does not match code_challenge.',
                httpStatusOverride: 401,
            );
        }
    }

    private function extractRegisteredResource(InstalledApp $app): ?string
    {
        $externalRuntime = $app->manifestSnapshot['external_runtime'] ?? null;
        if (! is_array($externalRuntime)) {
            return null;
        }

        $mcpResource = $externalRuntime['external_mcp']['resource_indicator'] ?? null;
        if (is_string($mcpResource) && trim($mcpResource) !== '') {
            return trim($mcpResource);
        }

        $runtimeResource = $externalRuntime['resource_indicator'] ?? null;

        return is_string($runtimeResource) && trim($runtimeResource) !== '' ? trim($runtimeResource) : null;
    }

    /**
     * Computes `manifest.scopes ∩ actor_role_caps ∩ active_app_seat [∩ requested_scopes]`.
     *
     * @param list<string> $actorRoleCapabilities
     * @param list<string> $seatAllowedScopes
     * @param list<string> $requestedScopes
     * @return non-empty-list<string>
     */
    private function intersectScopes(
        InstalledApp $app,
        array $actorRoleCapabilities,
        array $seatAllowedScopes,
        array $requestedScopes,
    ): array {
        $manifestScopes = $this->extractManifestScopes($app);
        $seatEffective = $seatAllowedScopes !== [] ? $seatAllowedScopes : $manifestScopes;

        $allowed = array_values(array_intersect($manifestScopes, $actorRoleCapabilities, $seatEffective));
        if ($app->lifecycleState === AppLifecycleState::GraceOverQuota) {
            $allowed = array_values(array_filter(
                $allowed,
                static fn (string $scope): bool => str_ends_with($scope, '.read') || str_ends_with($scope, '.view'),
            ));
        }

        if ($requestedScopes !== []) {
            $allowed = array_values(array_intersect($allowed, $requestedScopes));
        }

        $allowed = array_values(array_unique($allowed));
        sort($allowed, SORT_STRING);

        if ($allowed === []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'oauth.insufficient_scope',
                detail: 'Intersection of manifest.scopes, actor_role_caps, and active_app_seat produced zero scopes.',
                httpStatusOverride: 403,
            );
        }

        return $allowed;
    }

    /**
     * @return list<string>
     */
    private function extractManifestScopes(InstalledApp $app): array
    {
        $scopes = [];
        $explicit = $app->manifestSnapshot['external_runtime']['scopes'] ?? null;
        if (is_array($explicit)) {
            foreach ($explicit as $scope) {
                if (is_string($scope) && $scope !== '') {
                    $scopes[] = $scope;
                }
            }
        }

        $catalog = $app->manifestSnapshot['permissions']['catalog'] ?? [];
        if (is_array($catalog)) {
            foreach ($catalog as $entry) {
                if (is_array($entry) && is_string($entry['key'] ?? null) && $entry['key'] !== '') {
                    $scopes[] = $entry['key'];
                }
            }
        }

        return array_values(array_unique($scopes));
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function assertZeroTokenPassthrough(array $node): void
    {
        foreach ($node as $key => $value) {
            $normalized = strtolower((string) $key);
            if (in_array($normalized, self::FORBIDDEN_PASSTHROUGH_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'auth.session_token_passthrough_forbidden',
                    detail: sprintf('Forbidden CRM session field "%s" in partner OAuth token.', (string) $key),
                    httpStatusOverride: 403,
                );
            }
            if (is_array($value)) {
                $this->assertZeroTokenPassthrough($value);
            }
        }
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function signJwt(array $claims): string
    {
        $header = [
            'alg' => 'EdDSA',
            'kid' => $this->kid,
            'typ' => self::TOKEN_TYP,
        ];

        $signingInput = $this->base64UrlEncode($this->canonicalizer->canonicalizeValue($header, true))
            .'.'
            .$this->base64UrlEncode($this->canonicalizer->canonicalizeValue($claims, true));

        $sig = sodium_crypto_sign_detached($signingInput, $this->secretKey);

        return $signingInput.'.'.$this->base64UrlEncode($sig);
    }

    private function unauthorized(string $code, string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authentication,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: 401,
        );
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): ?string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder === 1) {
            return null;
        }
        $padded = $remainder === 0 ? $encoded : $encoded.str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
