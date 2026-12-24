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
    private static function host(array $values): ?string
    {
        if (count($values) !== 1 || !is_string($values[0])
            || !preg_match('/\A([a-z0-9.-]{2,253})(?::([1-9][0-9]{0,4}))?\z/iD', $values[0], $matches)
            || (isset($matches[2]) && (int) $matches[2] > 65535)
            || !filter_var($matches[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || str_ends_with($matches[1], '.')) {
            return null;
        }

        return strtolower($matches[1]);
    }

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
        $hostWithoutPort = self::host($request->headers->all('host'));
        if ($hostWithoutPort === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.public_host_unknown', 'Unknown public site host.');
        }

        if ($request->headers->has('x-forwarded-host')
            && self::host($request->headers->all('x-forwarded-host')) !== $hostWithoutPort) {
            throw new DomainProblem(ProblemCategory::Authorization, 'sites.host_spoofing_rejected', 'Mismatched Host and X-Forwarded-Host headers.');
        }

        $claim = $trustedDomains[$hostWithoutPort] ?? null;
        if (!is_array($claim)) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.public_host_unknown', 'Unknown public site host.');
        }

        foreach (['tenantBinding', 'companyId', 'siteId', 'domainClaimId'] as $field) {
            if (!is_string($claim[$field] ?? null) || trim($claim[$field]) === '' || preg_match('/[\x00-\x1f\x7f]/', $claim[$field])) {
                throw new DomainProblem(ProblemCategory::Authorization, 'sites.domain_binding_invalid', 'Incomplete trusted domain binding.');
            }
        }
        $tenantBinding = trim($claim['tenantBinding']);
        $companyId = strtolower(trim($claim['companyId']));
        $siteId = strtolower(trim($claim['siteId']));
        $domainClaimId = strtolower(trim($claim['domainClaimId']));

        return new self($hostWithoutPort, $tenantBinding, $companyId, $siteId, $domainClaimId);
    }
}
