<?php

declare(strict_types=1);

namespace FlexCrm\Gate;

require_once __DIR__.'/../../bin/workspace';
require_once __DIR__.'/checks/ChassisProductLiteralCheck.php';
require_once __DIR__.'/checks/VerticalZeroCorePollutionGate.php';

function scanNoMatches(string $pattern, array $files): int
{
    if ($files === []) {
        fwrite(STDERR, "Scanner received no paths\n");
        return 2;
    }
    $matched = false;
    foreach (array_chunk($files, 100) as $batch) {
        [$code, $output] = run(array_merge(['grep', '-nIE', '--', $pattern], $batch));
        if ($code > 1) {
            return $code;
        }
        if ($code === 0) {
            fwrite(STDERR, $output);
            $matched = true;
        }
    }
    return $matched ? 0 : 1;
}

function selfAudit(array $paths): int
{
    $pattern = '(^|[[:space:]])set[[:space:]]+\+e|php[[:space:]]+-r.*assert\(|^[[:space:]]*![[:space:]]+grep([[:space:]]|$)';
    return scanNoMatches($pattern, $paths) === 1 ? 0 : 98;
}

function trackedPaths(array $roots): array
{
    return array_values(array_filter(explode("\0", checked(array_merge(['git', 'ls-files', '-z', '--'], $roots))), 'strlen'));
}

/** @return list<string> */
function sourceFiles(array $roots): array
{
    $files = [];
    foreach ($roots as $root) {
        $paths = new \RecursiveDirectoryIterator(ROOT.'/'.$root, \FilesystemIterator::SKIP_DOTS);
        $production = new \RecursiveCallbackFilterIterator($paths, static fn (\SplFileInfo $entry): bool =>
            !$entry->isLink() && !in_array($entry->getFilename(), ['tests', 'vendor', 'storage'], true));
        foreach (new \RecursiveIteratorIterator($production) as $entry) {
            if (in_array($entry->getExtension(), ['php', 'sql', 'json'], true)) {
                $files[] = $entry->getPathname();
            }
        }
    }

    return $files;
}

function archChecks(): void
{
    $excludedCore = [
        ROOT.'/packages/sdk/src/Events/Finance/FinanceDocumentKind.php',
        ROOT.'/modules/crm/VerticalHost/manifests/aifina/app-manifest.v2.json',
    ];
    $core = array_values(array_filter(
        sourceFiles(['packages', 'modules/crm']),
        static fn (string $path): bool => !in_array($path, $excludedCore, true),
    ));
    requireThat($core !== [], 'No source files for the vertical isolation check');
    $verticals = array_filter(modules(), static fn (array $module): bool => $module['kind'] === 'vertical');
    $issues = VerticalZeroCorePollutionGate::violations(
        $core,
        sourceFiles(['modules/verticals']),
        $verticals,
        require ROOT.'/apps/crm/config/packman-schema.php',
        require ROOT.'/apps/crm/config/packman.php',
    );
    requireThat($issues === [], implode(PHP_EOL, $issues));
    $runtime = file_get_contents(ROOT.'/packages/runtime/src/Service.php');
    requireThat(str_contains($runtime, 'withEvents(discover: false)') && str_contains($runtime, "'cache.serializable_classes' => false"), 'W2 unsafe Laravel boot policy');
    $productionFiles = array_map(static fn (string $path): string => substr($path, strlen(ROOT) + 1),
        array_values(array_filter(sourceFiles(['apps', 'modules', 'packages']), static fn (string $path): bool => str_ends_with($path, '.php'))));
    $neutral = array_values(array_filter(
        $productionFiles,
        static fn (string $path): bool => str_starts_with($path, 'packages/') && !str_starts_with($path, 'packages/sdk/'),
    ));
    requireThat(scanNoMatches('(^|[^A-Za-z0-9_])(flexcrm|edufy|school_id|construction|smeta|ks2|402-fz)([^A-Za-z0-9_]|$)', $neutral) === 1,
        'W3 product literal or incomplete scan');
    requireThat(scanNoMatches('\bPDO[[:space:]]*::[[:space:]]*PGSQL_', $productionFiles) === 1, 'W5 obsolete PDO constant or incomplete scan');
    foreach ($productionFiles as $file) {
        if (!str_ends_with($file, 'ServiceProvider.php') || str_starts_with($file, 'packages/')) {
            continue;
        }
        $lines = file(ROOT.'/'.$file, FILE_IGNORE_NEW_LINES);
        requireThat(is_array($lines) && count($lines) <= SERVICE_PROVIDER_MAX_LOC, sprintf('W8 provider exceeds %d lines: %s', SERVICE_PROVIDER_MAX_LOC, $file));
        requireThat(preg_match('/\b(?:DB|Http|Redis|Storage)::|->(?:getPdo|connect)\s*\(/', implode("\n", $lines)) === 0, "W8 provider performs I/O: $file");
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    cli(static function () use ($argv): int {
        if (($argv[1] ?? null) === '--self-audit') {
            return selfAudit(array_slice($argv, 2) ?: trackedPaths(['tools/bin', 'tools/tests']));
        }
        requireThat(count($argv) === 1 || $argv === [$argv[0], '--workspace'], 'Usage: static-arch/run.php [--workspace|--self-audit]');
        $code = selfAudit(trackedPaths(['tools/bin', 'tools/tests']));
        if ($code !== 0) {
            return $code;
        }
        archChecks();
        echo "Static architecture checks passed\n";
        return 0;
    });
}
