<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Actions;

use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.releases.preview', transactional: false, summary: 'Preview a site release candidate diff without mutating state.')]
final readonly class PreviewSiteReleaseAction
{
    public function __construct(private PublishSiteRepository $repository) {}

    /**
     * @return array{
     *   siteId: string,
     *   baseVersion: int,
     *   activeReleaseId: ?string,
     *   manifestDigest: string,
     *   addedPaths: list<string>,
     *   changedPaths: list<string>,
     *   removedPaths: list<string>,
     *   mediaRefs: list<array{nodeId: string, revisionId: string}>,
     *   pageCount: int
     * }
     */
    public function execute(
        string $companyId,
        PublishSiteInput $input,
        ?ConnectionInterface $db = null,
    ): array {
        return $this->repository->previewRelease($companyId, $input, $db);
    }
}
