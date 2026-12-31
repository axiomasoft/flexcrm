<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Actions;

use Closure;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Modules\Sites\Infrastructure\Vaulter\PublicReleaseMediaClient;
use FlexCMS\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.releases.activate', transactional: false, summary: 'Activate or roll back to a previously published READY site release.')]
final readonly class ActivateSiteReleaseAction
{
    public function __construct(
        private PublishSiteRepository $repository,
        private ?PublicReleaseMediaClient $mediaClient = null,
        private ?PublicSitePublisherPort $publisher = null,
    ) {}

    /**
     * @param (Closure(ConnectionInterface, array<string, mixed>): void)|null $outboxWriter
     * @param (Closure(string, string): void)|null $cacheInvalidator
     * @return array{
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   previousReleaseId: ?string,
     *   version: int,
     *   manifestDigest: string,
     *   reason: string
     * }
     */
    public function execute(
        string $companyId,
        string $siteId,
        string $releaseId,
        int $expectedVersion,
        string $reason,
        ?Closure $outboxWriter = null,
        ?Closure $cacheInvalidator = null,
        ?ConnectionInterface $db = null,
    ): array {
        // S04: verify continuing media grants outside the DB transaction before CAS
        $inspection = $this->repository->inspectReleaseForActivation($companyId, $siteId, $releaseId, $db);
        if ($inspection['mediaRefs'] !== [] && $this->mediaClient !== null) {
            $this->mediaClient->verifyAllGrants(
                $companyId,
                $siteId,
                $inspection['operationId'],
                $inspection['mediaRefs'],
            );
        }

        $result = $this->repository->activateReadyRelease(
            $companyId,
            $siteId,
            $releaseId,
            $expectedVersion,
            $reason,
            $outboxWriter,
            $db,
        );

        // Purge previous release cache after pointer switch
        if ($cacheInvalidator !== null && $result['previousReleaseId'] !== null) {
            $cacheInvalidator($siteId, $result['previousReleaseId']);
        }

        // S04: notify external publisher strictly post-commit outside DB transaction
        if ($this->publisher !== null) {
            $this->publisher->activateRelease(
                $companyId,
                $siteId,
                $releaseId,
                $result['previousReleaseId'],
            );
        }

        return $result;
    }
}
