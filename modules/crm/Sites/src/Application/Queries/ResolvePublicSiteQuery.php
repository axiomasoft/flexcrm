<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Queries;

use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Modules\Sites\Presentation\Http\VerifiedPublicSiteHost;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;

#[Operation(id: 'sites.public.resolve', transactional: false, summary: 'Resolve a public site page from the active release for a verified host.')]
final readonly class ResolvePublicSiteQuery
{
    public function __construct(private PublishSiteRepository $repository) {}

    /**
     * @param array<string, array{publicUrl: string}> $mediaUrlByKey
     * @return array{
     *   siteId: string,
     *   hostname: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   path: string,
     *   title: string,
     *   blocks: list<array<string, mixed>>,
     *   manifestDigest: string,
     *   cacheKey: string
     * }
     */
    public function execute(
        VerifiedPublicSiteHost $verifiedHost,
        string $path,
        array $mediaUrlByKey = [],
        ?ConnectionInterface $db = null,
    ): array {
        return $this->repository->resolvePublicPage(
            $verifiedHost->companyId,
            $verifiedHost->siteId,
            $path,
            $mediaUrlByKey,
            $db,
        );
    }
}
