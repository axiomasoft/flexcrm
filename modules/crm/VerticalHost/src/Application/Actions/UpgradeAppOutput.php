<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class UpgradeAppOutput
{
    /**
     * @param list<string> $upgradedArtifactKeys
     * @param list<string> $preservedCustomizedKeys
     * @param array<string, list<string>> $skippedCriticalPermissions
     */
    public function __construct(
        public string $installedAppId,
        public string $slug,
        public string $previousVersion,
        public string $installedVersion,
        public string $seedChecksumSha256,
        public array $upgradedArtifactKeys,
        public array $preservedCustomizedKeys,
        public array $skippedCriticalPermissions,
    ) {}
}
