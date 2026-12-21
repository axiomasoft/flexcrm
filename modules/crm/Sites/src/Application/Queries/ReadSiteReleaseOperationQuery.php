<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Queries;

use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.releases.status', transactional: false, summary: 'Read status of a site release publish operation.')]
final readonly class ReadSiteReleaseOperationQuery
{
    public function __construct(private PublishSiteRepository $repository) {}

    /**
     * @return array{
     *   operationId: string,
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   status: string,
     *   resultRef: ?string,
     *   manifestDigest: string,
     *   publishedAt: ?string
     * }
     */
    public function execute(
        string $companyId,
        string $siteId,
        string $operationId,
        ?ConnectionInterface $db = null,
    ): array {
        return $this->repository->readOperationStatus($companyId, $siteId, $operationId, $db);
    }
}
