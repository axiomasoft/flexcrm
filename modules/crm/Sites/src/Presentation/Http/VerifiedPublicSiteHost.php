<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Presentation\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Illuminate\Http\Request;

/**
 * Resolves a verified public site host from the trusted ingress domain map.
 *
 * Explicitly ignores untrusted client-supplied forwarding or tenant headers
 * (X-Forwarded-Host, X-Original-Host, X-Tenant-Id, X-Company-Id) and rejects
 * unknown hosts or mismatched bindings before any tenant SQL is executed.
 */
final readonly class VerifiedPublicSiteHost
{
    private const string HOSTNAME_PATTERN = '/\A[a-z0-9][a-z0-9.-]{1,252}\z/';

    public function __construct(
        public string $hostname,
        public string $tenantBinding,
        public string $companyId,
        public string $siteId,
        public string $domainClaimId,
    ) {}

    /**
     * @param array<string, array{
     *   tenantBinding: string,
     *   companyId: string,
     *   siteId: string,
     *   domainClaimId: string
     * }> $trustedDomains
     */
    public static function resolveFromRequest(Request $request, array $trustedDomains): self
    {
        // Use the raw Host header (never X-Forwarded-Host / X-Original-Host)
        $rawHost = (string) $request->headers->get('host', '');
        $hostWithoutPort = strtolower(trim(explode(':', $rawHost, 2)[0]));

        if ($hostWithoutPort === '' || preg_match(self::HOSTNAME_PATTERN, $hostWithoutPort) !== 1) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.public_host_unknown', 'Unknown public site host.');
        }

        // Reject spoofed X-Forwarded-Host if it differs from Host
        $forwardedHost = $request->headers->get('x-forwarded-host');
        if (is_string($forwardedHost) && trim($forwardedHost) !== '') {
            $normalizedForwarded = strtolower(trim(explode(':', explode(',', $forwardedHost, 2)[0], 2)[0]));
            if ($normalizedForwarded !== $hostWithoutPort) {
                throw new DomainProblem(ProblemCategory::Authorization, 'sites.host_spoofing_rejected', 'Mismatched Host and X-Forwarded-Host headers.');
            }
        }

        $claim = $trustedDomains[$hostWithoutPort] ?? null;
        if (!is_array($claim)) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.public_host_unknown', 'Unknown public site host.');
        }

        $tenantBinding = trim((string) ($claim['tenantBinding'] ?? ''));
        $companyId = strtolower(trim((string) ($claim['companyId'] ?? '')));
        $siteId = strtolower(trim((string) ($claim['siteId'] ?? '')));
        $domainClaimId = strtolower(trim((string) ($claim['domainClaimId'] ?? '')));

        if ($tenantBinding === '' || $companyId === '' || $siteId === '' || $domainClaimId === '') {
            throw new DomainProblem(ProblemCategory::Authorization, 'sites.domain_binding_invalid', 'Incomplete trusted domain binding.');
        }

        return new self($hostWithoutPort, $tenantBinding, $companyId, $siteId, $domainClaimId);
    }
}
