<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Manifest;

use Flex\Panels\Data\NavGroupContribution;
use Flex\Panels\Data\NavItemContribution;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Registries\AppPlacementRegistry;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use Flex\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Settings\CrmSettingsHierarchy;
use FlexCrm\Sdk\CellModuleManifest;
use ReflectionClass;
use RuntimeException;

/**
 * Compiles the cross-cell AOT shell snapshot (`contracts/crm/shell-bootstrap-snapshot.json`)
 * from `architecture/manifests/modules.json` across all 6 FlexCRM macro-cells (`central`, `crm`,
 * `files`, `messenger`, `feed`, `ai`) into scalar-only `AppPlacementRegistry` and `NavigationRegistry`
 * payloads for `ShellBootstrapController` (`ui-bootstrap/v1`).
 */
final readonly class CrossCellShellSnapshotCompiler
{
    public const string SCHEMA_VERSION = 'ui-bootstrap/v1';

    public const string SNAPSHOT_FORMAT = 'flexcrm.cross-cell-shell-snapshot.v1';

    public const int EXPECTED_MODULE_COUNT = 36;

    public const string DEFAULT_OUTPUT_PATH = 'contracts/crm/shell-bootstrap-snapshot.json';

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function compile(string $repoRoot): array
    {
        $root = rtrim($repoRoot, '/');
        $modulesJsonPath = $root.'/architecture/manifests/modules.json';
        if (! is_file($modulesJsonPath)) {
            throw new RuntimeException(sprintf('modules.json not found at "%s".', $modulesJsonPath));
        }

        /** @var array<string, mixed> $modulesDoc */
        $modulesDoc = json_decode((string) file_get_contents($modulesJsonPath), true, flags: JSON_THROW_ON_ERROR);
        $rawModules = $modulesDoc['modules'] ?? null;
        if (! is_array($rawModules)) {
            throw new RuntimeException('modules.json missing modules list.');
        }

        /** @var list<array{id: string, cell: string, path: string, composer_package: string}> $declared */
        $declared = [];
        foreach ($rawModules as $row) {
            if (! is_array($row) || ($row['kind'] ?? 'core') === 'library') {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            $cell = (string) ($row['cell'] ?? '');
            $path = (string) ($row['path'] ?? '');
            $composerPackage = isset($row['composer_package']) && is_string($row['composer_package'])
                ? $row['composer_package']
                : '';
            if ($composerPackage === '' && $path !== '') {
                $composerFile = $root.'/'.$path.'/composer.json';
                if (is_file($composerFile)) {
                    $composerJson = json_decode((string) file_get_contents($composerFile), true, flags: JSON_THROW_ON_ERROR);
                    if (is_array($composerJson) && is_string($composerJson['name'] ?? null)) {
                        $composerPackage = $composerJson['name'];
                    }
                }
            }
            $declared[] = [
                'id' => $id,
                'cell' => $cell,
                'path' => $path,
                'composer_package' => $composerPackage,
            ];
        }

        if (count($declared) !== self::EXPECTED_MODULE_COUNT) {
            throw new RuntimeException(sprintf(
                'Expected %d non-library modules in modules.json, found %d.',
                self::EXPECTED_MODULE_COUNT,
                count($declared),
            ));
        }

        $placementRegistry = new AppPlacementRegistry();
        $navigationRegistry = self::createBaseNavigationRegistry();

        /** @var list<array<string, mixed>> $moduleEntries */
        $moduleEntries = [];
        $missing = [];
        foreach ($declared as $row) {
            $manifest = $this->discoverModuleManifest($root.'/'.$row['path']);
            if (! $manifest instanceof CellModuleManifest) {
                $missing[] = sprintf('%s (%s)', $row['id'], $row['path']);
                continue;
            }

            $serializedPlacements = [];
            foreach ($manifest->placements() as $placement) {
                $serializedPlacements[] = $placement->toArray();
                $placementRegistry->register($placement);

                $groupId = match ($placement->slot) {
                    PlacementSlot::LEFT_NAV_PRIMARY => 'primary',
                    PlacementSlot::LEFT_NAV_APPS => 'more',
                    default => 'secondary',
                };

                $navigationRegistry->registerItem(new NavItemContribution(
                    id: $placement->placementId,
                    groupId: $groupId,
                    labelKey: 'shell.nav.'.$placement->placementId,
                    target: NavTarget::spa($placement->entrypoint),
                    fallbackLabel: $placement->title,
                    icon: self::iconForApp($placement->appSlug),
                    requiredPermission: $placement->requiredPermission,
                    requiredFeature: $placement->requiredAppSlot,
                    sort: $placement->sortOrder,
                ));
            }

            $moduleEntries[] = [
                'id' => $row['id'],
                'slug' => $manifest->moduleSlug(),
                'cell' => $manifest->cellId(),
                'composer_package' => $manifest->composerPackage(),
                'placements' => $serializedPlacements,
            ];
        }

        if ($missing !== []) {
            throw new RuntimeException(sprintf(
                'Missing ModuleContract manifest(s) for: %s',
                implode(', ', $missing),
            ));
        }

        usort(
            $moduleEntries,
            static function (array $a, array $b): int {
                $cmp = strcmp((string) $a['cell'], (string) $b['cell']);

                return $cmp !== 0 ? $cmp : strcmp((string) $a['id'], (string) $b['id']);
            },
        );

        $hierarchy = new CrmSettingsHierarchy();

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'snapshot_format' => self::SNAPSHOT_FORMAT,
            'compiled_from' => 'architecture/manifests/modules.json',
            'cells' => SdkManifestBridge::CANONICAL_CELLS,
            'modules_count' => count($moduleEntries),
            'modules' => $moduleEntries,
            'navigation' => $navigationRegistry->compile(),
            // The build includes every declaration. Only a request can evaluate user grants.
            'placements' => array_map(static fn (AppPlacementDescriptor $item): array => $item->toArray(), $placementRegistry->all()),
            'settings_hierarchy' => [
                'levels' => $hierarchy->levels(),
                'default_level' => $hierarchy->defaultLevel(),
            ],
        ];
    }

    #[\NoDiscard]
    public function compileJson(string $repoRoot): string
    {
        return json_encode(
            $this->compile($repoRoot),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n";
    }

    private function discoverModuleManifest(string $moduleDir): ?CellModuleManifest
    {
        $srcDir = $moduleDir.'/src';
        if (! is_dir($srcDir)) {
            return null;
        }

        $scanDirs = array_values(array_filter(
            [$srcDir, $srcDir.'/Infrastructure', $srcDir.'/Presentation/Manifest'],
            is_dir(...),
        ));
        $candidates = [];
        foreach ($scanDirs as $dir) {
            $manifestFiles = glob($dir.'/*Manifest.php');
            $moduleFiles = glob($dir.'/*Module.php');
            foreach ([
                ...($manifestFiles !== false ? $manifestFiles : []),
                ...($moduleFiles !== false ? $moduleFiles : []),
            ] as $file) {
                $candidates[] = $file;
            }
        }
        $candidates = array_values(array_unique($candidates));
        sort($candidates, SORT_STRING);

        foreach ($candidates as $file) {
            $raw = file_get_contents($file);
            if (! is_string($raw) || preg_match('/\b(?:CellModuleManifest|VerticalModuleContract)\b/', $raw) !== 1) {
                continue;
            }

            $fqcn = $this->extractDeclaredClass($file);
            if ($fqcn === null) {
                continue;
            }
            if (! class_exists($fqcn)) {
                require_once $file;
            }
            if (! class_exists($fqcn)) {
                continue;
            }

            $ref = new ReflectionClass($fqcn);
            if ($ref->isAbstract() || $ref->isInterface() || ! $ref->implementsInterface(CellModuleManifest::class)) {
                continue;
            }

            $ctor = $ref->getConstructor();
            if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            $instance = $ref->newInstance();
            if ($instance instanceof CellModuleManifest) {
                return $instance;
            }
        }

        return null;
    }

    private function extractDeclaredClass(string $filePath): ?string
    {
        $source = file_get_contents($filePath);
        if (! is_string($source)) {
            return null;
        }

        $tokens = token_get_all($source);
        $count = count($tokens);
        $namespace = '';

        for ($i = 0; $i < $count; ++$i) {
            $tok = $tokens[$i];
            if (! is_array($tok)) {
                continue;
            }

            if ($tok[0] === T_NAMESPACE) {
                $nsParts = '';
                for (++$i; $i < $count; ++$i) {
                    $t = $tokens[$i];
                    if ($t === ';' || $t === '{') {
                        break;
                    }
                    if (is_array($t) && ($t[0] === T_STRING || $t[0] === T_NAME_QUALIFIED || $t[0] === T_NS_SEPARATOR)) {
                        $nsParts .= $t[1];
                    }
                }
                $namespace = trim($nsParts, '\\');
                continue;
            }

            if ($tok[0] === T_CLASS) {
                $prevIdx = $i - 1;
                while ($prevIdx >= 0 && is_array($tokens[$prevIdx]) && $tokens[$prevIdx][0] === T_WHITESPACE) {
                    --$prevIdx;
                }
                if ($prevIdx >= 0 && is_array($tokens[$prevIdx]) && $tokens[$prevIdx][0] === T_DOUBLE_COLON) {
                    continue;
                }
                for (++$i; $i < $count; ++$i) {
                    $t = $tokens[$i];
                    if (is_array($t) && $t[0] === T_STRING) {
                        return $namespace !== '' ? $namespace.'\\'.$t[1] : $t[1];
                    }
                }
            }
        }

        return null;
    }

    private static function createBaseNavigationRegistry(): NavigationRegistry
    {
        return (new NavigationRegistry())
            ->registerGroup(new NavGroupContribution(
                id: 'primary',
                labelKey: 'shell.nav.group.primary',
                fallbackLabel: 'Primary',
            ))
            ->registerGroup(new NavGroupContribution(
                id: 'teamwork',
                labelKey: 'shell.nav.group.teamwork',
                fallbackLabel: 'Teamwork',
                after: 'primary',
            ))
            ->registerGroup(new NavGroupContribution(
                id: 'secondary',
                labelKey: 'shell.nav.group.secondary',
                fallbackLabel: 'Management',
                after: 'teamwork',
            ))
            ->registerGroup(new NavGroupContribution(
                id: 'more',
                labelKey: 'shell.nav.group.more',
                fallbackLabel: 'More',
                after: 'secondary',
            ));
    }

    private static function iconForApp(string $appSlug): string
    {
        return match ($appSlug) {
            'messenger' => 'message-circle',
            'feed' => 'newspaper',
            'files' => 'hard-drive',
            'ai' => 'sparkles',
            default => 'layers',
        };
    }
}
