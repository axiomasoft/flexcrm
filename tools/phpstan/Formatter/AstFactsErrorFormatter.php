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

use const FlexCrm\Gate\CELLS;
use const FlexCrm\Gate\ROOT;

final class AstFactsErrorFormatter implements ErrorFormatter
{
    public function __construct(private TableErrorFormatter $table)
    {
    }

    public function formatErrors(AnalysisResult $analysisResult, Output $output): int
    {
        $statusFile = getenv('FLEXCRM_AST_STATUS');
        $coverage = ['status' => 'partial', 'errors' => $analysisResult->getTotalErrorsCount(), 'collectors' => count(ExportAstFactsRule::COLLECTORS)];
        if ($analysisResult->hasErrors()) {
            if ($statusFile !== false) {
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
            if ($directory !== false) {
                requireThat(in_array($cell, CELLS, true), 'FLEXCRM_AST_CELL must name the analyzed cell');
                $repo = realpath(ROOT).'/';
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
                    $file = $item->getFilePath();
                    $relative = str_starts_with($file, $repo) ? substr($file, strlen($repo)) : '';
                    if ($collector === null || !$belongs($relative)) {
                        continue;
                    }
                    $files[$relative] = true;
                    foreach ($item->getData() as $fact) {
                        requireThat(is_array($fact) && is_int($fact['line'] ?? null), 'Malformed collected fact: '.$collector);
                        if ($collector === 'call_edges' && !isset($fact['symbol']) && !isset($fact['transaction_edges'])
                            && preg_match('/(?:Wire|Tariff|AzGuard|StateMachine|Route|::transaction)/i', $fact['target'] ?? '') !== 1) {
                            continue;
                        }
                        if (isset($fact['transaction_edges'])) {
                            $fact['transaction_edges'] = array_values(array_filter($fact['transaction_edges'], static fn (array $edge): bool =>
                                preg_match('/(?:FlexCrm|Wire|Tariff|AzGuard|StateMachine|Client|Storage|S3|ClamAv|Redis|^curl_|^file_|^fopen$)/i', $edge['target']) === 1));
                        }
                        if (isset($fact['target'])) {
                            foreach ($moduleCells as $namespace => $targetCell) {
                                if (str_starts_with($fact['target'], $namespace.'\\') || str_starts_with($fact['target'], $namespace.'::')) {
                                    $fact['target_cell'] = $targetCell;
                                    break;
                                }
                            }
                        }
                        $rows[$collector][] = ['path' => $relative] + $fact;
                    }
                }
                requireThat($files !== [], 'AST analysis collected no files for '.$cell);
                foreach ($rows as &$group) {
                    usort($group, static fn (array $a, array $b): int =>
                        [$a['path'], $a['line'], encoded($a)] <=> [$b['path'], $b['line'], encoded($b)]);
                }
                unset($group);
                $coverage['scanned_php_files'] = count($files);
                $coverage['status'] = 'complete';
                $document = ['schema_version' => 'flexcrm.ast-facts.v2', 'cell' => $cell, 'source_sha256' => sourceFacts($revision)[$cell],
                    'coverage' => $coverage, 'facts' => $rows];
                $artifact = [$directory.'/'.$cell.'.json', $document];
            }
            $coverage['status'] = 'complete';
            if ($statusFile !== false) {
                writeJson($statusFile, ['coverage' => $coverage]);
            }
            if ($artifact !== null) {
                writeJson($artifact[0], $artifact[1], pretty: false);
            }
        } catch (\Throwable $error) {
            $coverage['status'] = 'partial';
            $coverage['errors'] = max(1, $coverage['errors']);
            if ($statusFile !== false) {
                writeJson($statusFile, ['coverage' => $coverage]);
            }
            $output->writeRaw(encoded(['coverage' => $coverage, 'export_error' => $error->getMessage()]));
            return 1;
        }
        $output->writeRaw(encoded(['coverage' => $coverage]));
        return 0;
    }
}
