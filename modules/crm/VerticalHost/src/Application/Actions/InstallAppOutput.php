<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;

final readonly class InstallAppOutput
{
    /**
     * @param list<string> $seededArtifactKeys
     */
    public function __construct(
        public string $installedAppId,
        public string $appCode,
        public string $slug,
        public AppLifecycleState $lifecycleState,
        public string $installedVersion,
        public string $seedChecksumSha256,
        public array $seededArtifactKeys,
    ) {}
}
