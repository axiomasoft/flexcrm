<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PHPStan\Command\AnalysisResult;
use PHPStan\Command\ErrorFormatter\ErrorFormatter;
use PHPStan\Command\ErrorFormatter\TableErrorFormatter;
use PHPStan\Command\Output;

use function FlexCrm\Gate\cellRoots;
use function FlexCrm\Gate\encoded;
use function FlexCrm\Gate\modules;
use function FlexCrm\Gate\requireThat;
use function FlexCrm\Gate\sourceFacts;
use function FlexCrm\Gate\writeJson;

use const FlexCrm\Gate\ROOT;

final class AstFactsErrorFormatter implements ErrorFormatter
{
    public function __construct(private TableErrorFormatter $table)
    {
    }

    public function formatErrors(AnalysisResult $analysisResult, Output $output): int
    {
        $statusFile = getenv('FLEXCRM_AST_STATUS');
        $coverage = [
            'status' => 'partial',
            'errors' => $analysisResult->getTotalErrorsCount(),
            'collectors' => count(ExportAstFactsRule::COLLECTORS),
        ];

        if ($analysisResult->hasErrors() || $analysisResult->hasInternalErrors()) {
            if ($statusFile !== false && $statusFile !== '') {
                writeJson($statusFile, ['coverage' => $coverage]);
            }
            $output->writeRaw(encoded(['coverage' => $coverage]));
            $this->table->formatErrors($analysisResult, $output);

            return 1;
        }

        $artifact = null;
        try {
            $directory = getenv('FLEXCRM_AST_OUT_DIR');
            $revision = getenv('CANDIDATE_SHA') ?: 'HEAD';
            $cell = getenv('FLEXCRM_AST_CELL');
            $exportEnabled = getenv('FLEX_EXPORT_AST_FACTS') === '1';
            $resolver = ManifestPathResolver::default();
            $allCells = $resolver->allCells();

            if ($directory !== false && $directory !== '' && $exportEnabled) {
                requireThat(is_string($cell) && in_array($cell, $allCells, true), 'FLEXCRM_AST_CELL must name a canonical cell');
                /** @var string $cell */
                $repo = (realpath(ROOT) ?: ROOT).'/';
                $paths = array_merge(cellRoots($cell), ['packages']);
                $belongs = static function (string $path) use ($paths): bool {
                    foreach ($paths as $root) {
                        if (str_starts_with($path, $root.'/')) {
                            return true;
                        }
                    }

                    return false;
                };

                $rows = array_fill_keys(array_values(ExportAstFactsRule::COLLECTORS), []);
                $moduleCells = [];
                foreach (modules() as $module) {
                    foreach ([$module['namespace'], ...($module['namespace_aliases'] ?? [])] as $namespace) {
                        $moduleCells[$namespace] = $module['cell'];
                    }
                }
                uksort($moduleCells, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

                $files = [];
                foreach ($analysisResult->getCollectedData() as $item) {
                    $collector = ExportAstFactsRule::COLLECTORS[$item->getCollectorType()] ?? null;
                    $file = realpath($item->getFilePath()) ?: $item->getFilePath();
                    $relative = str_starts_with($file, $repo) ? substr($file, strlen($repo)) : '';
                    if ($collector === null || ! $belongs($relative)) {
                        continue;
                    }
                    $files[$relative] = true;
                    foreach ($item->getData() as $fact) {
                        requireThat(is_array($fact) && is_int($fact['line'] ?? null), 'Malformed collected fact: '.$collector);
                        if (($fact['kind'] ?? null) === 'file_seen') {
                            continue;
                        }
                        if (isset($fact['target'])) {
                            foreach ($moduleCells as $namespace => $targetCell) {
                                if (str_starts_with((string) $fact['target'], $namespace.'\\')
                                    || str_starts_with((string) $fact['target'], $namespace.'::')) {
                                    $fact['target_cell'] = $targetCell;
                                    break;
                                }
                            }
                        }
                        $rows[$collector][] = ['path' => $relative] + $fact;
                    }
                }

                requireThat($files !== [], 'AST analysis collected no files for '.$cell);
                $expectedFiles = [];
                $ignoredDirs = ['vendor', '.private-vendor', 'storage', 'node_modules', '.git', '.build', 'generated'];
                foreach (array_unique($paths) as $relRoot) {
                    $absRoot = $repo.$relRoot;
                    if (! is_dir($absRoot)) {
                        continue;
                    }
                    $iter = new \RecursiveIteratorIterator(
                        new \RecursiveCallbackFilterIterator(
                            new \RecursiveDirectoryIterator($absRoot, \FilesystemIterator::SKIP_DOTS),
                            static function (\SplFileInfo $entry) use ($ignoredDirs): bool {
                                if ($entry->isLink()) {
                                    return false;
                                }
                                if ($entry->isDir()) {
                                    return ! in_array($entry->getFilename(), $ignoredDirs, true);
                                }

                                return true;
                            },
                        ),
                    );
                    /** @var \SplFileInfo $item */
                    foreach ($iter as $item) {
                        if (! $item->isFile() || ! str_ends_with($item->getFilename(), '.php')) {
                            continue;
                        }
                        $absPath = str_replace('\\', '/', $item->getPathname());
                        $relPath = str_starts_with($absPath, $repo) ? substr($absPath, strlen($repo)) : '';
                        if ($relPath === '' || preg_match('~\Aapps/[^/]+/bootstrap/cache/~', $relPath) === 1) {
                            continue;
                        }
                        $expectedFiles[$relPath] = true;
                    }
                }
                $missingFiles = array_keys(array_diff_key($expectedFiles, $files));
                requireThat(
                    $missingFiles === [],
                    sprintf(
                        'Partial AST analysis for %s cannot overwrite complete facts (%d of %d PHP files missing, e.g. %s)',
                        $cell,
                        count($missingFiles),
                        count($expectedFiles),
                        $missingFiles[0] ?? '',
                    ),
                );
                foreach ($rows as &$group) {
                    usort($group, static fn (array $a, array $b): int =>
                        [$a['path'], $a['line'], $a['kind'] ?? '', encoded($a)] <=> [$b['path'], $b['line'], $b['kind'] ?? '', encoded($b)]);
                }
                unset($group);

                $coverage['scanned_php_files'] = count($files);
                $coverage['status'] = 'complete';
                $document = [
                    'schema_version' => 'flexcrm.ast-facts.v2',
                    'cell' => $cell,
                    'source_sha256' => sourceFacts($revision)[$cell],
                    'coverage' => $coverage,
                    'facts' => $rows,
                ];
                $artifact = [rtrim($directory, '/').'/'.$cell.'.json', $document];
            }

            $coverage['status'] = 'complete';
            if ($statusFile !== false && $statusFile !== '') {
                writeJson($statusFile, ['coverage' => $coverage]);
            }
            if ($artifact !== null) {
                writeJson($artifact[0], $artifact[1], pretty: false);
            }
        } catch (\Throwable $error) {
            $coverage['status'] = 'partial';
            $coverage['errors'] = max(1, $coverage['errors']);
            if ($statusFile !== false && $statusFile !== '') {
                writeJson($statusFile, ['coverage' => $coverage]);
            }
            $output->writeRaw(encoded(['coverage' => $coverage, 'export_error' => $error->getMessage()]));

            return 1;
        }

        $output->writeRaw(encoded(['coverage' => $coverage]));

        return 0;
    }
}
