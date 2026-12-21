<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Actions;

use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.domains.bind', transactional: false, summary: 'Bind a verified ingress domain claim to a site.')]
final readonly class BindSiteDomainAction
{
    public function __construct(private PublishSiteRepository $repository) {}

    /**
     * @param array<string, array{
     *   tenantBinding: string,
     *   companyId: string,
     *   siteId: string,
     *   domainClaimId: string
     * }> $trustedDomains
     * @return array{siteId: string, hostname: string, domainClaimId: string, proofRef: string, version: int}
     */
    public function execute(
        string $companyId,
        string $siteId,
        string $hostname,
        string $proofRef,
        ?int $expectedVersion,
        array $trustedDomains,
        ?ConnectionInterface $db = null,
    ): array {
        return $this->repository->bindDomain(
            $companyId,
            $siteId,
            $hostname,
            $proofRef,
            $expectedVersion,
            $trustedDomains,
            $db,
        );
    }
}
