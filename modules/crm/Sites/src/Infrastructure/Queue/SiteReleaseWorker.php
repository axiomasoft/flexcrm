<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure\Queue;

use Closure;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Modules\Sites\Infrastructure\Vaulter\PublicReleaseMediaClient;
use Illuminate\Database\ConnectionInterface;

/**
 * Asynchronous worker for `sites.release.publish` durable intents (S04/S05/S06).
 *
 * 1. Verifies/grants public copies for all referenced media via Files Wire OUTSIDE DB transaction.
 * 2. Performs atomic CAS switch of active_release_id + outbox event in one local transaction.
 * 3. Invalidates previous release cache after commit.
 */
final readonly class SiteReleaseWorker
{
    public const string OPERATION_TYPE = 'sites.release.publish';

    public function __construct(
        private PublishSiteRepository $repository,
        private ?PublicReleaseMediaClient $mediaClient = null,
        private ?PublicSitePublisherPort $publisher = null,
    ) {}

    /**
     * @param array{
     *   companyId: string,
     *   siteId: string,
     *   releaseId: string,
     *   operationId: string,
     *   expectedVersion: int,
     *   mediaRefs?: list<array{nodeId: string, revisionId: string}>
     * } $intent
     * @param (Closure(ConnectionInterface, array<string, mixed>): void)|null $outboxWriter
     * @param (Closure(string, string): void)|null $cacheInvalidator
     * @return array{
     *   operationId: string,
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   previousReleaseId: ?string,
     *   version: int,
     *   status: string,
     *   manifestDigest: string,
     *   mediaGrants: array<string, array{
     *     grantId: string,
     *     nodeId: string,
     *     revisionId: string,
     *     publicCopyKey: string,
     *     publicUrl: string,
     *     digest: string
     *   }>
     * }
     */
    public function handle(
        array $intent,
        ?Closure $outboxWriter = null,
        ?Closure $cacheInvalidator = null,
        ?ConnectionInterface $db = null,
    ): array {
        $companyId = $intent['companyId'];
        $siteId = $intent['siteId'];
        $releaseId = $intent['releaseId'];
        $operationId = $intent['operationId'];
        $expectedVersion = $intent['expectedVersion'];
        $mediaRefs = $intent['mediaRefs'] ?? [];

        // S04: external Files/Vaulter I/O strictly outside DB transaction
        $mediaGrants = [];
        if ($mediaRefs !== [] && $this->mediaClient !== null) {
            $mediaGrants = $this->mediaClient->verifyAllGrants(
                $companyId,
                $siteId,
                $operationId,
                $mediaRefs,
            );
        }

        // Single local transaction: CAS active_release_id + outbox event
        $result = $this->repository->commitReleaseSwitch(
            $companyId,
            $siteId,
            $releaseId,
            $operationId,
            $expectedVersion,
            $outboxWriter,
            $db,
        );

        // Post-commit cache invalidation for old release
        if ($cacheInvalidator !== null && $result['previousReleaseId'] !== null && $result['previousReleaseId'] !== $releaseId) {
            $cacheInvalidator($siteId, $result['previousReleaseId']);
        }

        // S04: external publisher adapter executes strictly post-commit outside DB transaction
        if ($this->publisher !== null) {
            $this->publisher->publishRelease(
                $companyId,
                $siteId,
                $releaseId,
                $result['manifestDigest'],
                $result,
            );
            $this->publisher->activateRelease(
                $companyId,
                $siteId,
                $releaseId,
                $result['previousReleaseId'],
            );
        }

        $result['mediaGrants'] = $mediaGrants;

        if ($db !== null) {
            $binding = (new \FlexCrm\Modules\Sites\Application\Actions\BindStoreToReleaseAction())
                ->findForRelease($db, $companyId, $siteId, $releaseId);
            if ($binding !== null) {
                $result['storeBinding'] = $binding;
            }
        }

        return $result;
    }
}
