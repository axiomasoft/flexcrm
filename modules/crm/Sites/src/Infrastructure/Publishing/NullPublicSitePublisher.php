<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure\Publishing;

use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;

/**
 * Default cloud implementation of `PublicSitePublisherPort` for CRM-local public site serving.
 */
final readonly class NullPublicSitePublisher implements PublicSitePublisherPort
{
    public const string TARGET = 'crm_sites_local';

    public function publishRelease(
        string $companyId,
        string $siteId,
        string $releaseId,
        string $manifestDigest,
        array $releasePayload = [],
    ): array {
        return [
            'target' => self::TARGET,
            'releaseId' => $releaseId,
            'manifestDigest' => $manifestDigest,
            'published' => true,
        ];
    }

    public function activateRelease(
        string $companyId,
        string $siteId,
        string $releaseId,
        ?string $previousReleaseId = null,
    ): array {
        return [
            'target' => self::TARGET,
            'releaseId' => $releaseId,
            'previousReleaseId' => $previousReleaseId,
            'activated' => true,
        ];
    }
}
