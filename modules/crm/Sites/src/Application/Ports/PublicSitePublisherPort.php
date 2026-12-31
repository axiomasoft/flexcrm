<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Ports;

/**
 * Pure port for publishing and activating immutable site releases on a public rendering target.
 *
 * Implementations live outside `modules/crm/Sites` (e.g. `NullPublicSitePublisher` for cloud
 * CRM-local serving, or `flexcrm/bridge-sites-flexcms` in `ModularBox` deployments).
 * Zero `FlexCMS\*` imports are permitted in `modules/crm/Sites`.
 */
interface PublicSitePublisherPort
{
    /**
     * Publishes an immutable release candidate payload to the target public site renderer.
     *
     * @param array<string, mixed> $releasePayload
     * @return array{target: string, releaseId: string, manifestDigest: string, published: bool}
     */
    public function publishRelease(
        string $companyId,
        string $siteId,
        string $releaseId,
        string $manifestDigest,
        array $releasePayload = [],
    ): array;

    /**
     * Switches the active release pointer on the target public site renderer.
     *
     * @return array{target: string, releaseId: string, previousReleaseId: ?string, activated: bool}
     */
    public function activateRelease(
        string $companyId,
        string $siteId,
        string $releaseId,
        ?string $previousReleaseId = null,
    ): array;
}
