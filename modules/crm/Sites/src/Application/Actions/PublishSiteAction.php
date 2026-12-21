<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Actions;

use Closure;
use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.releases.publish', transactional: false, summary: 'Record durable publish intent for an immutable site release candidate.')]
final readonly class PublishSiteAction
{
    public function __construct(
        private PublishSiteRepository $repository,
        private BindStoreToReleaseAction $bindStore = new BindStoreToReleaseAction(),
    ) {}

    /**
     * @param (Closure(string, string, string, string): void)|null $storeVerifier
     * @return array{
     *   operationId: string,
     *   siteId: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   expectedVersion: int,
     *   manifestDigest: string,
     *   status: string,
     *   statusUrl: string,
     *   mediaRefs: list<array{nodeId: string, revisionId: string}>,
     *   storeBinding?: array{
     *     id: string,
     *     siteId: string,
     *     releaseId: string,
     *     storeId: string,
     *     priceChannelId: string,
     *     fulfillmentRef: string,
     *     configuration: array<string, mixed>,
     *     bindingDigest: string
     *   }
     * }
     */
    public function execute(
        string $companyId,
        string $actorId,
        PublishSiteInput $input,
        string $operationId,
        ?ConnectionInterface $db = null,
        ?Closure $storeVerifier = null,
    ): array {
        $result = $this->repository->recordPublishIntent($companyId, $actorId, $input, $operationId, $db);

        if ($input->storeBinding !== null && $db !== null) {
            $result['storeBinding'] = $this->bindStore->execute(
                $db,
                $companyId,
                $input->siteId,
                $result['releaseId'],
                $input->storeBinding,
                $storeVerifier,
            );
        }

        return $result;
    }
}
