<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Gate;

use DOMDocument;
use DOMElement;
use DOMXPath;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Enforces ADR-N35 / S13 100% test discovery bijection:
 * - Scans every `*Test.php` under `{packages,modules,apps,tools}` (excluding `vendor/` and `.private-vendor/`).
 * - Parses root `phpunit.xml` `<testsuites>` (`<directory>`, `<file>`, `<exclude>`).
 * - Fails closed on any orphaned `*Test.php` file, duplicate suite assignment, or forbidden local `apps/* /phpunit*.xml*`.
 */
final readonly class OrphanedTestFileCheck
{
    /** @var list<string> */
    private const array SCAN_ROOTS = ['packages', 'modules', 'apps', 'tools'];

    /** @var list<string> */
    private const array IGNORED_DIRS = ['vendor', '.private-vendor', 'node_modules', 'storage', '.git', '.build', 'Fixtures'];

    /**
     * Checks a repository (or test fixture) root against its root `phpunit.xml`.
     *
     * @return array{
     *   ok: bool,
     *   discovered_count: int,
     *   discovery_sha256: string,
     *   covered_count: int,
     *   orphaned_files: list<string>,
     *   duplicate_files: list<string>,
     *   local_app_phpunit_configs: list<string>,
     *   suites: array<string, int>,
     * }
     */
    #[\NoDiscard]
    public function check(string $rootDir, string $phpunitXmlRelPath = 'phpunit.xml'): array
    {
        $root = rtrim(str_replace('\\', '/', realpath($rootDir) ?: $rootDir), '/');
        $suites = $this->filesBySuite($root, $phpunitXmlRelPath);
        $discovered = $this->discoverTestFiles($root);
        $localAppConfigs = $this->findLocalAppPhpunitConfigs($root);
        $assignments = [];
        foreach ($suites as $files) {
            foreach ($files as $file) {
                $assignments[$file] = ($assignments[$file] ?? 0) + 1;
            }
        }

        $orphaned = [];
        $duplicates = [];
        $coveredCount = 0;

        foreach ($discovered as $relPath) {
            $ownerCount = $assignments[$relPath] ?? 0;
            if ($ownerCount === 0) {
                $orphaned[] = $relPath;
            } else {
                ++$coveredCount;
                if ($ownerCount > 1) {
                    $duplicates[] = $relPath;
                }
            }
        }

        sort($orphaned, SORT_STRING);
        sort($duplicates, SORT_STRING);
        sort($localAppConfigs, SORT_STRING);

        return [
            'ok' => $orphaned === [] && $duplicates === [] && $localAppConfigs === [],
            'discovered_count' => count($discovered),
            'discovery_sha256' => hash('sha256', implode("\0", $discovered)),
            'covered_count' => $coveredCount,
            'orphaned_files' => $orphaned,
            'duplicate_files' => $duplicates,
            'local_app_phpunit_configs' => $localAppConfigs,
            'suites' => array_map(count(...), $suites),
        ];
    }

    /**
     * @return list<string>
     */
    private function discoverTestFiles(string $root): array
    {
        $files = [];
        foreach (self::SCAN_ROOTS as $subRoot) {
            $dir = $root.'/'.$subRoot;
            if (! is_dir($dir)) {
                continue;
            }

            $iter = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                    static function (SplFileInfo $entry): bool {
                        if ($entry->isLink()) {
                            return false;
                        }
                        if ($entry->isDir()) {
                            return ! in_array($entry->getFilename(), self::IGNORED_DIRS, true);
                        }

                        return true;
                    },
                ),
            );

            /** @var SplFileInfo $item */
            foreach ($iter as $item) {
                if (! $item->isFile() || ! str_ends_with($item->getFilename(), 'Test.php')) {
                    continue;
                }
                $abs = str_replace('\\', '/', $item->getPathname());
                $rel = str_starts_with($abs, $root.'/') ? substr($abs, strlen($root) + 1) : $abs;
                $files[] = $rel;
            }
        }

        sort($files, SORT_STRING);

        return array_values(array_unique($files));
    }

    /**
     * @return list<string>
     */
    private function findLocalAppPhpunitConfigs(string $root): array
    {
        $appsDir = $root.'/apps';
        if (! is_dir($appsDir)) {
            return [];
        }

        $found = [];
        $cells = scandir($appsDir);
        if (! is_array($cells)) {
            return [];
        }

        foreach ($cells as $cell) {
            if ($cell === '.' || $cell === '..') {
                continue;
            }
            $cellDir = $appsDir.'/'.$cell;
            if (! is_dir($cellDir)) {
                continue;
            }
            $matches = glob($cellDir.'/phpunit*.xml*') ?: [];
            foreach ($matches as $match) {
                if (is_file($match)) {
                    $abs = str_replace('\\', '/', $match);
                    $found[] = str_starts_with($abs, $root.'/') ? substr($abs, strlen($root) + 1) : $abs;
                }
            }
        }

        sort($found, SORT_STRING);

        return $found;
    }

    /** @return array<string, list<string>> Suite name to repository-relative test files. */
    public function filesBySuite(string $rootDir, string $phpunitXmlRelPath = 'phpunit.xml'): array
    {
        $root = rtrim(str_replace('\\', '/', realpath($rootDir) ?: $rootDir), '/');
        $xmlPath = $root.'/'.ltrim($phpunitXmlRelPath, '/');
        if (! is_file($xmlPath) || ! is_readable($xmlPath)) {
            throw new RuntimeException(sprintf('Root PHPUnit configuration missing: %s', $xmlPath));
        }

        $doc = new DOMDocument();
        $loaded = @$doc->load($xmlPath, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (! $loaded || $doc->documentElement === null) {
            throw new RuntimeException(sprintf('Malformed PHPUnit XML configuration: %s', $xmlPath));
        }

        $xmlDir = rtrim(str_replace('\\', '/', dirname($xmlPath)), '/');
        $xpath = new DOMXPath($doc);
        $suites = $xpath->query('/phpunit/testsuites/testsuite');
        if ($suites === false) {
            return [];
        }

        $filesBySuite = [];
        foreach ($suites as $suiteNode) {
            if (! $suiteNode instanceof DOMElement) {
                continue;
            }
            $suiteName = $suiteNode->getAttribute('name') ?: 'unnamed';
            $excludedPaths = [];
            foreach ($suiteNode->childNodes as $child) {
                if ($child instanceof DOMElement && $child->nodeName === 'exclude') {
                    $ex = $this->resolveRelative($root, $xmlDir, trim($child->textContent));
                    if ($ex !== null) {
                        $excludedPaths[] = $ex;
                    }
                }
            }

            /** @var array<string, true> $suiteFiles */
            $suiteFiles = [];

            foreach ($suiteNode->childNodes as $child) {
                if (! $child instanceof DOMElement) {
                    continue;
                }

                if ($child->nodeName === 'file') {
                    $rel = $this->resolveRelative($root, $xmlDir, trim($child->textContent));
                    if ($rel !== null && is_file($root.'/'.$rel) && ! $this->isExcluded($rel, $excludedPaths)) {
                        $suiteFiles[$rel] = true;
                    }
                } elseif ($child->nodeName === 'directory') {
                    $suffix = $child->getAttribute('suffix') ?: 'Test.php';
                    $dirRel = $this->resolveRelative($root, $xmlDir, trim($child->textContent));
                    if ($dirRel === null || ! is_dir($root.'/'.$dirRel)) {
                        continue;
                    }
                    $iter = new RecursiveIteratorIterator(
                        new RecursiveCallbackFilterIterator(
                            new RecursiveDirectoryIterator($root.'/'.$dirRel, FilesystemIterator::SKIP_DOTS),
                            static function (SplFileInfo $entry): bool {
                                if ($entry->isLink()) {
                                    return false;
                                }
                                if ($entry->isDir()) {
                                    return ! in_array($entry->getFilename(), self::IGNORED_DIRS, true);
                                }

                                return true;
                            },
                        ),
                    );
                    /** @var SplFileInfo $item */
                    foreach ($iter as $item) {
                        if (! $item->isFile() || ! str_ends_with($item->getFilename(), $suffix)) {
                            continue;
                        }
                        $abs = str_replace('\\', '/', $item->getPathname());
                        $rel = str_starts_with($abs, $root.'/') ? substr($abs, strlen($root) + 1) : $abs;
                        if (! $this->isExcluded($rel, $excludedPaths)) {
                            $suiteFiles[$rel] = true;
                        }
                    }
                }
            }

            $filesBySuite[$suiteName] = array_merge($filesBySuite[$suiteName] ?? [], array_keys($suiteFiles));
        }

        return $filesBySuite;
    }

    private function resolveRelative(string $root, string $xmlDir, string $rawPath): ?string
    {
        if ($rawPath === '') {
            return null;
        }
        $candidate = str_starts_with($rawPath, '/') ? $rawPath : $xmlDir.'/'.$rawPath;
        $resolved = realpath($candidate);
        if (! is_string($resolved)) {
            return null;
        }
        $norm = str_replace('\\', '/', $resolved);
        if (! str_starts_with($norm, $root.'/')) {
            return null;
        }

        return substr($norm, strlen($root) + 1);
    }

    /**
     * @param list<string> $excludedPaths
     */
    private function isExcluded(string $relPath, array $excludedPaths): bool
    {
        foreach ($excludedPaths as $excluded) {
            if ($relPath === $excluded || str_starts_with($relPath, rtrim($excluded, '/').'/')) {
                return true;
            }
        }

        return false;
    }
}
