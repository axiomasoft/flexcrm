<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;

/**
 * Enforces Tier 3A vs Tier 3B security posture differentiation for `external_app` installs:
 * - `verified_partner`: forces `effective_hitl_policy = 'always_confirm'`,
 *   `taint_mark = 'external_partner_untrusted'`, forbids `allow-same-origin` in `sandbox_flags`,
 *   and blocks `pii_policy = 'certified_ru_processor_dpa'` without signed Control Plane attestation.
 * - `first_party_sibling`: allows `certified_ru_processor_dpa` and declared per-tool HITL policies.
 */
final readonly class ExternalAppSecurityPolicyEvaluator
{
    public const string TAINT_FIRST_PARTY_NATIVE = 'first_party_native';
    public const string TAINT_FIRST_PARTY_SIBLING = 'first_party_sibling';
    public const string TAINT_EXTERNAL_PARTNER_UNTRUSTED = 'external_partner_untrusted';

    public const string HITL_ALWAYS_CONFIRM = 'always_confirm';
    public const string HITL_CONFIRM_ON_WRITE = 'confirm_on_write';
    public const string HITL_AUTO_READ_ONLY_VERIFIED = 'auto_read_only_verified';

    public const string PII_CERTIFIED_RU_DPA = 'certified_ru_processor_dpa';
    public const string PII_MASK_STRICT_152FZ = 'mask_strict_152fz';
    public const string PII_DENY_FIELDS = 'deny_pii_fields';

    /** @var list<string> */
    public const array SAFE_IFRAME_SANDBOX_FLAGS = [
        'allow-scripts',
        'allow-forms',
        'allow-downloads',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_SANDBOX_FLAGS = [
        'allow-same-origin',
        'allow-top-navigation',
        'allow-top-navigation-by-user-activation',
    ];

    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ?string $controlPlaneEd25519PublicKey = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {}

    /**
     * Evaluates effective security posture for an installed app.
     *
     * @param ?array<string, mixed> $controlPlaneDpaAttestation
     * @param ?list<string> $requestedSandboxFlags
     * @return array{
     *   trust_tier: string,
     *   effective_hitl_policy: string,
     *   taint_mark: string,
     *   pii_policy: string,
     *   sandbox_flags: list<string>
     * }
     */
    #[\NoDiscard]
    public function evaluate(
        InstalledApp $app,
        ?array $controlPlaneDpaAttestation = null,
        ?array $requestedSandboxFlags = null,
    ): array {
        $sandboxFlags = $this->resolveSandboxFlags($requestedSandboxFlags);

        $externalRuntime = is_array($app->manifestSnapshot['external_runtime'] ?? null)
            ? $app->manifestSnapshot['external_runtime']
            : [];
        $declaredPiiPolicy = (string) ($externalRuntime['pii_policy'] ?? self::PII_MASK_STRICT_152FZ);

        if ($app->trustTier === 'verified_partner') {
            if ($declaredPiiPolicy === self::PII_CERTIFIED_RU_DPA) {
                $this->assertSignedControlPlaneDpaAttestation($app, $controlPlaneDpaAttestation);
            } elseif (! in_array($declaredPiiPolicy, [self::PII_MASK_STRICT_152FZ, self::PII_DENY_FIELDS], true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.invalid_pii_policy',
                    detail: sprintf('Unsupported pii_policy "%s" for verified_partner.', $declaredPiiPolicy),
                );
            }

            return [
                'trust_tier' => $app->trustTier,
                'effective_hitl_policy' => self::HITL_ALWAYS_CONFIRM,
                'taint_mark' => self::TAINT_EXTERNAL_PARTNER_UNTRUSTED,
                'pii_policy' => $declaredPiiPolicy,
                'sandbox_flags' => $sandboxFlags,
            ];
        }

        if ($app->trustTier === 'first_party_sibling') {
            return [
                'trust_tier' => $app->trustTier,
                'effective_hitl_policy' => self::HITL_CONFIRM_ON_WRITE,
                'taint_mark' => self::TAINT_FIRST_PARTY_SIBLING,
                'pii_policy' => $declaredPiiPolicy,
                'sandbox_flags' => $sandboxFlags,
            ];
        }

        if ($app->trustTier === 'first_party_native') {
            return [
                'trust_tier' => $app->trustTier,
                'effective_hitl_policy' => self::HITL_CONFIRM_ON_WRITE,
                'taint_mark' => self::TAINT_FIRST_PARTY_NATIVE,
                'pii_policy' => self::PII_CERTIFIED_RU_DPA,
                'sandbox_flags' => $sandboxFlags,
            ];
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'vertical_host.unknown_trust_tier',
            detail: sprintf('Unknown trust_tier "%s".', $app->trustTier),
        );
    }

    /**
     * Forces `always_confirm` for `verified_partner` regardless of manifest declaration.
     */
    #[\NoDiscard]
    public function resolveEffectiveToolHitlPolicy(InstalledApp $app, ?string $declaredHitlPolicy = null): string
    {
        if ($app->trustTier === 'verified_partner') {
            return self::HITL_ALWAYS_CONFIRM;
        }

        if (in_array($declaredHitlPolicy, [
            self::HITL_ALWAYS_CONFIRM,
            self::HITL_CONFIRM_ON_WRITE,
            self::HITL_AUTO_READ_ONLY_VERIFIED,
        ], true)) {
            return $declaredHitlPolicy;
        }

        return self::HITL_CONFIRM_ON_WRITE;
    }

    /**
     * @param ?list<string> $requestedFlags
     * @return list<string>
     */
    #[\NoDiscard]
    public function resolveSandboxFlags(?array $requestedFlags = null): array
    {
        if ($requestedFlags === null) {
            return self::SAFE_IFRAME_SANDBOX_FLAGS;
        }

        $out = [];
        foreach ($requestedFlags as $flag) {
            $normalized = strtolower(trim($flag));
            if ($normalized === '') {
                continue;
            }
            if (in_array($normalized, self::FORBIDDEN_SANDBOX_FLAGS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'vertical_host.sandbox_flag_forbidden',
                    detail: sprintf('Sandbox flag "%s" is strictly forbidden for external app frames.', $normalized),
                    context: ['forbidden_flag' => $normalized],
                    httpStatusOverride: 403,
                );
            }
            if (in_array($normalized, self::SAFE_IFRAME_SANDBOX_FLAGS, true)) {
                $out[] = $normalized;
            }
        }

        return $out !== [] ? array_values(array_unique($out)) : self::SAFE_IFRAME_SANDBOX_FLAGS;
    }

    /**
     * @param ?array<string, mixed> $attestation
     */
    private function assertSignedControlPlaneDpaAttestation(InstalledApp $app, ?array $attestation): void
    {
        if ($attestation === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.dpa_attestation_required',
                detail: 'verified_partner cannot use pii_policy=certified_ru_processor_dpa without a signed Control Plane attestation.',
                context: ['app_slug' => $app->slug],
                httpStatusOverride: 403,
            );
        }

        $signatureB64 = $attestation['signature_ed25519'] ?? null;
        $claims = $attestation['claims'] ?? null;

        if (! is_string($signatureB64) || $signatureB64 === '' || ! is_array($claims)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.dpa_attestation_invalid',
                detail: 'Malformed Control Plane DPA attestation envelope.',
                httpStatusOverride: 403,
            );
        }

        if (
            ($claims['certified'] ?? false) !== true
            || ($claims['app_slug'] ?? null) !== $app->slug
            || ($claims['account_id'] ?? null) !== $app->accountId
            || ($claims['pii_policy'] ?? null) !== self::PII_CERTIFIED_RU_DPA
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.dpa_attestation_mismatch',
                detail: 'Control Plane DPA attestation claims do not match installed app or account.',
                httpStatusOverride: 403,
            );
        }

        $expiresAt = $claims['expires_at_unix'] ?? null;
        $nowUnix = ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
        if (! is_int($expiresAt) || $nowUnix >= $expiresAt) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.dpa_attestation_expired',
                detail: 'Control Plane DPA attestation has expired.',
                httpStatusOverride: 403,
            );
        }

        if ($this->controlPlaneEd25519PublicKey === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.dpa_attestation_key_unconfigured',
                detail: 'Control Plane Ed25519 public key is required to verify DPA attestation.',
                httpStatusOverride: 403,
            );
        }

        $sigBytes = base64_decode($signatureB64, true);
        if (! is_string($sigBytes) || strlen($sigBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.dpa_attestation_invalid',
                detail: 'Invalid Ed25519 signature bytes in DPA attestation.',
                httpStatusOverride: 403,
            );
        }

        $canonicalClaims = $this->canonicalizer->canonicalizeValue($claims, true);
        if (! sodium_crypto_sign_verify_detached($sigBytes, $canonicalClaims, $this->controlPlaneEd25519PublicKey)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.dpa_attestation_invalid_signature',
                detail: 'Control Plane DPA attestation Ed25519 signature verification failed.',
                httpStatusOverride: 403,
            );
        }
    }
}
