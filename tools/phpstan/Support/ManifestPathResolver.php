<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use RuntimeException;

/**
 * Longest-prefix segment-boundary path and namespace resolver backed by
 * `architecture/manifests/modules.json` and `architecture/manifests/cells.json`.
 *
 * Works seamlessly for both canonical 2-level modules (`modules/<cell>/<Module>/`),
 * vertical modules (`modules/verticals/<Vertical>/`), and legacy 1-level modules
 * (`modules/{messenger,notifications,feed,audit}/`) prior to E3.1.
 */
final class ManifestPathResolver
{
    /** @var list<string> */
    public const array DEFAULT_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    private static ?self $defaultInstance = null;

    private readonly string $repoRoot;

    /** @var list<array<string, mixed>> */
    private readonly array $modulesByLongestPath;

    /** @var list<array{namespace: string, module: array<string, mixed>}> */
    private readonly array $modulesByLongestNamespace;

    /** @var list<string> */
    private readonly array $cells;

    /**
     * @param ?list<array<string, mixed>> $modulesOverride
     * @param ?list<string> $cellsOverride
     */
    public function __construct(?string $repoRoot = null, ?array $modulesOverride = null, ?array $cellsOverride = null)
    {
        $root = $repoRoot ?? dirname(__DIR__, 3);
        $this->repoRoot = rtrim(str_replace('\\', '/', realpath($root) ?: $root), '/');

        $modules = $modulesOverride ?? $this->loadModulesFromDisk();
        $this->cells = $cellsOverride ?? $this->loadCellsFromDisk();

        // Sort modules by descending normalized path length for longest-prefix matching
        $byPath = [];
        $seenPaths = [];
        foreach ($modules as $module) {
            if (! is_string($module['path'] ?? null) || ! is_string($module['id'] ?? null)) {
                continue;
            }
            $normalizedPath = trim(str_replace('\\', '/', $module['path']), '/');
            if (isset($seenPaths[$normalizedPath]) && $seenPaths[$normalizedPath] !== $module['id']) {
                throw new RuntimeException(sprintf(
                    'Ambiguous module manifest path "%s" owned by both "%s" and "%s".',
                    $normalizedPath,
                    $seenPaths[$normalizedPath],
                    $module['id'],
                ));
            }
            $seenPaths[$normalizedPath] = $module['id'];
            $module['path'] = $normalizedPath;
            $byPath[] = $module;
        }
        usort(
            $byPath,
            static fn (array $a, array $b): int => [strlen((string) $b['path']), (string) $a['id']] <=> [strlen((string) $a['path']), (string) $b['id']],
        );
        $this->modulesByLongestPath = $byPath;

        // Index FQCN prefixes including namespace_aliases sorted by descending length
        $nsEntries = [];
        foreach ($byPath as $module) {
            $prefixes = [];
            if (is_string($module['namespace'] ?? null) && $module['namespace'] !== '') {
                $prefixes[] = trim($module['namespace'], '\\');
            }
            foreach ($module['namespace_aliases'] ?? [] as $alias) {
                if (is_string($alias) && $alias !== '') {
                    $prefixes[] = trim($alias, '\\');
                }
            }
            foreach ($prefixes as $prefix) {
                $nsEntries[] = ['namespace' => $prefix, 'module' => $module];
            }
        }
        usort(
            $nsEntries,
            static fn (array $a, array $b): int => strlen($b['namespace']) <=> strlen($a['namespace']),
        );
        $this->modulesByLongestNamespace = $nsEntries;
    }

    public static function default(): self
    {
        return self::$defaultInstance ??= new self();
    }

    public static function resetDefault(): void
    {
        self::$defaultInstance = null;
    }

    public function repoRoot(): string
    {
        return $this->repoRoot;
    }

    /**
     * @return list<string>
     */
    public function allCells(): array
    {
        return $this->cells;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allModules(): array
    {
        return $this->modulesByLongestPath;
    }

    public function toRelativePath(string $filePath): string
    {
        $normalized = str_replace('\\', '/', $filePath);
        if (str_starts_with($normalized, $this->repoRoot.'/')) {
            return substr($normalized, strlen($this->repoRoot) + 1);
        }

        $real = realpath($filePath);
        if (is_string($real)) {
            $realNorm = str_replace('\\', '/', $real);
            if (str_starts_with($realNorm, $this->repoRoot.'/')) {
                return substr($realNorm, strlen($this->repoRoot) + 1);
            }
        }

        // Fallback: anchor from known top-level monorepo directories if passed from a fixture path
        if (preg_match('~(?:^|/)((?:modules|apps|packages|tools|contracts|architecture)/.+)\z~', $normalized, $m) === 1) {
            return $m[1];
        }

        return ltrim($normalized, '/');
    }

    /**
     * Resolves a file path to its owning module manifest entry via longest segment-boundary prefix.
     *
     * @return ?array<string, mixed>
     */
    public function resolveModuleByPath(string $filePath): ?array
    {
        $rel = $this->toRelativePath($filePath);

        foreach ($this->modulesByLongestPath as $module) {
            $prefix = (string) $module['path'];
            if ($rel === $prefix || str_starts_with($rel, $prefix.'/')) {
                return $module;
            }
        }

        return null;
    }

    /**
     * Resolves a file path to its owning module ID (e.g. `Sales`, `Messenger`, `Construction`).
     * Falls back to 2-level `modules/<cell>/<Module>/` convention when an unlisted module path is analysed in fixtures.
     */
    public function resolveOwnerByPath(string $filePath): ?string
    {
        $module = $this->resolveModuleByPath($filePath);
        if ($module !== null && is_string($module['id'] ?? null)) {
            return $module['id'];
        }

        $rel = $this->toRelativePath($filePath);
        if (preg_match('~\Amodules/('.implode('|', $this->cells).')/(src)/~', $rel, $m) === 1 && $m[2] === 'src') {
            return ucfirst($m[1]);
        }
        if (preg_match('~\Amodules/(?:verticals|'.implode('|', $this->cells).')/([A-Za-z0-9_]+)/~', $rel, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Returns an explicit owner tag for every repo path (`<ModuleId>`, `app:<cell>`, `package:<name>`, `tools`), or null if unknown.
     */
    public function resolveExplicitOwnerByPath(string $filePath): ?string
    {
        $moduleOwner = $this->resolveOwnerByPath($filePath);
        if ($moduleOwner !== null) {
            return $moduleOwner;
        }

        $rel = $this->toRelativePath($filePath);
        if (preg_match('~\Aapps/([a-z0-9_-]+)/~', $rel, $m) === 1) {
            return 'app:'.$m[1];
        }
        if (preg_match('~\Apackages/([a-z0-9_-]+)/~', $rel, $m) === 1) {
            return 'package:'.$m[1];
        }
        if ($rel === 'tools' || str_starts_with($rel, 'tools/')) {
            return 'tools';
        }

        return null;
    }

    /**
     * Resolves the owning cell ID for a file path.
     */
    public function resolveCellByPath(string $filePath): ?string
    {
        $module = $this->resolveModuleByPath($filePath);
        if ($module !== null && is_string($module['cell'] ?? null)) {
            return $module['cell'];
        }

        $rel = $this->toRelativePath($filePath);
        if (preg_match('~\Aapps/([a-z0-9_-]+)/~', $rel, $m) === 1 && in_array($m[1], $this->cells, true)) {
            return $m[1];
        }
        if (preg_match('~\Amodules/([a-z0-9_-]+)/~', $rel, $m) === 1) {
            if ($m[1] === 'verticals') {
                return 'crm';
            }
            if (in_array($m[1], $this->cells, true)) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * Resolves an FQCN (including `namespace_aliases`) to its owning module manifest entry.
     *
     * @return ?array<string, mixed>
     */
    public function resolveModuleByClass(string $fqcn): ?array
    {
        $normalized = ltrim($fqcn, '\\');
        foreach ($this->modulesByLongestNamespace as $entry) {
            $ns = $entry['namespace'];
            if ($normalized === $ns || str_starts_with($normalized, $ns.'\\')) {
                return $entry['module'];
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadModulesFromDisk(): array
    {
        $manifestPath = $this->repoRoot.'/architecture/manifests/modules.json';
        if (! is_file($manifestPath)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($decoded) || ! is_array($decoded['modules'] ?? null)) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return array_values(array_filter($decoded['modules'], 'is_array'));
    }

    /**
     * @return list<string>
     */
    private function loadCellsFromDisk(): array
    {
        $cellsPath = $this->repoRoot.'/architecture/manifests/cells.json';
        if (is_file($cellsPath)) {
            $decoded = json_decode((string) file_get_contents($cellsPath), true);
            if (is_array($decoded) && is_array($decoded['cells'] ?? null)) {
                $ids = [];
                foreach ($decoded['cells'] as $entry) {
                    if (is_array($entry) && is_string($entry['id'] ?? null) && $entry['id'] !== '') {
                        $ids[] = $entry['id'];
                    } elseif (is_string($entry) && $entry !== '') {
                        $ids[] = $entry;
                    }
                }
                if ($ids !== []) {
                    return array_values(array_unique($ids));
                }
            }
        }

        return self::DEFAULT_CELLS;
    }
}
