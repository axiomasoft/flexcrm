<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Panels;

use FlexCMS\Panels\Data\NavGroupContribution;
use FlexCMS\Panels\Data\NavItemContribution;
use FlexCMS\Panels\Registries\AppPlacementRegistry;
use FlexCMS\Panels\Registries\NavigationRegistry;
use Throwable;

/**
 * Loads the cross-cell AOT shell snapshot (`contracts/crm/shell-bootstrap-snapshot.json`)
 * compiled from `architecture/manifests/modules.json` into `AppPlacementRegistry` and `NavigationRegistry`.
 *
 * Fails closed to empty registries if the snapshot file is unavailable or malformed.
 */
final readonly class CrossCellShellSnapshotLoader
{
    public const string DEFAULT_RELATIVE_PATH = 'contracts/crm/shell-bootstrap-snapshot.json';

    private string $snapshotPath;

    public function __construct(?string $snapshotPath = null)
    {
        $this->snapshotPath = $snapshotPath ?? dirname(__DIR__, 6).'/'.self::DEFAULT_RELATIVE_PATH;
    }

    public function snapshotPath(): string
    {
        return $this->snapshotPath;
    }

    /**
     * @return array{
     *     placements: AppPlacementRegistry,
     *     navigation: NavigationRegistry,
     *     modulesCount: int,
     * }
     */
    #[\NoDiscard]
    public function load(): array
    {
        $placements = new AppPlacementRegistry();
        $navigation = new NavigationRegistry();

        if (! is_file($this->snapshotPath) || ! is_readable($this->snapshotPath)) {
            return [
                'placements' => $placements,
                'navigation' => $navigation,
                'modulesCount' => 0,
            ];
        }

        try {
            $raw = file_get_contents($this->snapshotPath);
            if (! is_string($raw) || $raw === '') {
                return [
                    'placements' => $placements,
                    'navigation' => $navigation,
                    'modulesCount' => 0,
                ];
            }

            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return [
                    'placements' => $placements,
                    'navigation' => $navigation,
                    'modulesCount' => 0,
                ];
            }

            /** @var array<string, mixed> $decoded */
            $placements->loadFromSnapshotArray($decoded);

            $navData = $decoded['navigation'] ?? null;
            if (is_array($navData)) {
                foreach ((array) ($navData['groups'] ?? []) as $rawGroup) {
                    if (is_array($rawGroup)) {
                        /** @var array<string, mixed> $rawGroup */
                        $navigation->registerGroup(NavGroupContribution::fromArray($rawGroup));
                    }
                }
                foreach ((array) ($navData['items'] ?? []) as $rawItem) {
                    if (is_array($rawItem)) {
                        /** @var array<string, mixed> $rawItem */
                        $navigation->registerItem(NavItemContribution::fromArray($rawItem));
                    }
                }
            }

            $modulesCount = isset($decoded['modules_count']) && is_int($decoded['modules_count'])
                ? $decoded['modules_count']
                : 0;

            return [
                'placements' => $placements,
                'navigation' => $navigation,
                'modulesCount' => $modulesCount,
            ];
        } catch (Throwable) {
            return [
                'placements' => new AppPlacementRegistry(),
                'navigation' => new NavigationRegistry(),
                'modulesCount' => 0,
            ];
        }
    }
}
