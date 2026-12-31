<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

require_once __DIR__.'/../../bin/workspace';
require_once __DIR__.'/../../../modules/central/Provisioning/src/Domain/Migrations/ManifestValidator.php';
$analysisAutoload = getenv('FLEXCRM_ANALYSIS_AUTOLOAD');
if (is_string($analysisAutoload) && $analysisAutoload !== '' && is_file($analysisAutoload)) {
    require_once $analysisAutoload;
} elseif (is_file(__DIR__.'/../../testing/autoload-platform.php')) {
    require_once __DIR__.'/../../testing/autoload-platform.php';
}

if (is_file(__DIR__.'/../../vendor/autoload.php')) {
    require_once __DIR__.'/../../vendor/autoload.php';
} else {
    require_once __DIR__.'/../Support/ManifestPathResolver.php';
    foreach (glob(__DIR__.'/../Collectors/*Collector.php') ?: [] as $collectorFile) {
        require_once $collectorFile;
    }
    require_once __DIR__.'/../Formatter/AstFactsErrorFormatter.php';
}

use function FlexCrm\Gate\json;
use function FlexCrm\Gate\modules;
use function FlexCrm\Gate\writeJson;

use const FlexCrm\Gate\ROOT;

/**
 * Cross-file AST facts verification & guarded export rule (S14).
 *
 * Aggregates all 9 AST collectors, enforces W4/W9/W10/W11/W12 invariants,
 * uses strict `ownsTableStrict()` prefix semantics, initializes all 6 cells
 * from `architecture/manifests/cells.json` (via `ManifestPathResolver`), and
 * guards fact-file export against PHPStan Issue #15659 (`FLEX_EXPORT_AST_FACTS=1`,
 * `!$node->isOnlyFilesAnalysis()`, and completeness markers across all 6 cells).
 *
 * @implements Rule<CollectedDataNode>
 */
final class ExportAstFactsRule implements Rule
{
    /** @var array<class-string, string> */
    public const array COLLECTORS = [
        WireHandlerBindingCollector::class => 'wire_handler_bindings',
        ContainerPortBindingCollector::class => 'container_port_bindings',
        SqlTableAccessCollector::class => 'sql_table_access',
        CallEdgeCollector::class => 'call_edges',
        CapabilityUseCollector::class => 'capability_uses',
        McpToolBindingCollector::class => 'mcp_tool_bindings',
        TariffGateCollector::class => 'tariff_gates',
        AzGuardPermissionCollector::class => 'azguard_permissions',
        RlsMigrationCollector::class => 'rls_migrations',
    ];

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    /**
     * Strict table-ownership matcher replacing buggy `ownsPrefix`.
     *
     * - Prefix entries ending in `_` (e.g. `tsk_`, `sys_saved_view_`) match via `str_starts_with($table, $prefix)`.
     * - Exact entries without trailing `_` (e.g. `sys_saved_view`, `sys_saved`) require exact equality `$table === $prefix`,
     *   preventing false positives such as `'sys_saved'` matching `'sys_saved_view'` or `'sys_saved_view'` matching `'sys_saved_views'`.
     */
    public static function ownsTableStrict(string $table, string $prefix): bool
    {
        if ($prefix === '') {
            return false;
        }
        if (str_ends_with($prefix, '_')) {
            return str_starts_with($table, $prefix);
        }

        return $table === $prefix;
    }

    /**
     * PHPStan Issue #15659 guard: permits writing `ast-facts/*.json` ONLY when:
     * 1. `FLEX_EXPORT_AST_FACTS === '1'`
     * 2. `!$isOnlyFilesAnalysis` (never on partial/single-file analysis)
     * 3. All expected cells (6 cells from `cells.json` / `ManifestPathResolver`) have completeness markers.
     *
     * @param list<string> $observedCells
     * @param ?list<string> $expectedCells
     */
    public static function shouldExportFacts(
        bool $isOnlyFilesAnalysis,
        array $observedCells,
        ?array $expectedCells = null,
        ?string $exportEnvValue = null,
    ): bool {
        $flag = $exportEnvValue ?? (getenv('FLEX_EXPORT_AST_FACTS') ?: '');
        if ($flag !== '1') {
            return false;
        }
        if ($isOnlyFilesAnalysis) {
            return false;
        }

        $required = $expectedCells ?? ManifestPathResolver::default()->allCells();
        if ($required === []) {
            return false;
        }

        $observedMap = array_fill_keys($observedCells, true);
        foreach ($required as $cell) {
            if (! isset($observedMap[$cell])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Exports deterministic per-cell AST fact JSON artifacts into `$outDir` ONLY if
     * all Issue #15659 guards pass. Returns `true` if artifacts were written, `false` otherwise.
     *
     * @param ?list<string> $expectedCells
     */
    public static function exportFactsIfPermitted(
        CollectedDataNode $node,
        string $outDir,
        ?array $expectedCells = null,
        ?string $exportEnvValue = null,
    ): bool {
        $resolver = ManifestPathResolver::default();
        $requiredCells = $expectedCells ?? $resolver->allCells();

        /** @var array<string, array<string, list<array<string, mixed>>>> $perCellFacts */
        $perCellFacts = [];
        /** @var array<string, array<string, true>> $perCellSeenFiles */
        $perCellSeenFiles = [];
        foreach ($requiredCells as $cellId) {
            $perCellFacts[$cellId] = array_fill_keys(array_values(self::COLLECTORS), []);
            $perCellSeenFiles[$cellId] = [];
        }

        foreach (self::COLLECTORS as $collectorClass => $bucket) {
            foreach ($node->get($collectorClass) as $file => $facts) {
                $rel = $resolver->toRelativePath((string) $file);
                $fileCell = $resolver->resolveCellByPath((string) $file);
                foreach ($facts as $fact) {
                    $factCell = is_string($fact['cell'] ?? null) ? $fact['cell'] : $fileCell;
                    if ($factCell === null || ! isset($perCellFacts[$factCell])) {
                        continue;
                    }
                    $perCellSeenFiles[$factCell][$rel] = true;
                    if (($fact['kind'] ?? null) === 'file_seen') {
                        continue;
                    }
                    $perCellFacts[$factCell][$bucket][] = ['path' => $rel] + $fact;
                }
            }
        }

        $observedCells = [];
        foreach ($perCellSeenFiles as $cellId => $files) {
            if ($files !== []) {
                $observedCells[] = $cellId;
            }
        }

        if (! self::shouldExportFacts($node->isOnlyFilesAnalysis(), $observedCells, $requiredCells, $exportEnvValue)) {
            return false;
        }

        if (! is_dir($outDir) && ! mkdir($outDir, 0755, true) && ! is_dir($outDir)) {
            return false;
        }

        $canonicalizer = class_exists(JcsCanonicalizer::class) ? new JcsCanonicalizer() : null;

        foreach ($requiredCells as $cellId) {
            foreach ($perCellFacts[$cellId] as &$group) {
                usort($group, static function (array $a, array $b) use ($canonicalizer): int {
                    $ja = $canonicalizer !== null ? $canonicalizer->canonicalizeValue($a) : json_encode($a, JSON_THROW_ON_ERROR);
                    $jb = $canonicalizer !== null ? $canonicalizer->canonicalizeValue($b) : json_encode($b, JSON_THROW_ON_ERROR);

                    return [$a['path'] ?? '', $a['line'] ?? 0, $a['kind'] ?? '', $ja]
                        <=> [$b['path'] ?? '', $b['line'] ?? 0, $b['kind'] ?? '', $jb];
                });
            }
            unset($group);

            $doc = [
                'schema_version' => 'flexcrm.ast-facts.v2',
                'cell' => $cellId,
                'coverage' => [
                    'status' => 'complete',
                    'errors' => 0,
                    'collectors' => count(self::COLLECTORS),
                    'scanned_php_files' => count($perCellSeenFiles[$cellId]),
                ],
                'facts' => $perCellFacts[$cellId],
            ];
            writeJson(rtrim($outDir, '/').'/'.$cellId.'.json', $doc, pretty: false);
        }

        return true;
    }

    private function error(string $gate, string $message, string $file, int $line = 1): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message("$gate $message")->file($file)->line($line)
            ->identifier('flexcrm.'.strtolower($gate))->nonIgnorable()->build();
    }

    /**
     * @param array<string, mixed> $fact
     * @param array<string, array<string, mixed>> $modules
     * @param list<array<string, mixed>> $allowed
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function transactionIssues(array $fact, string $file, array $modules, array $allowed): array
    {
        $errors = [];
        if (($fact['unresolved_callback'] ?? false) && ($fact['owner'] ?? null) !== null) {
            $errors[] = $this->error('W4', 'Transaction callback cannot be audited', $file, (int) ($fact['line'] ?? 1));
        }
        foreach ($fact['transaction_edges'] ?? [] as $edge) {
            $target = (string) $edge['target'];
            if (preg_match('/(?:WireClient|Http|PendingRequest|ClientInterface|S3Client|ClamAv|CurlWireTransport|Redis|RemoteCustodyTransportInterface|Storage)::|^(?:curl_exec|file_get_contents|file_put_contents|fopen|fsockopen|stream_socket_client)$/i', $target) === 1) {
                $errors[] = $this->error('W4', "I/O in transaction: $target", $file, (int) $edge['line']);
            }
            if (AzGuardPermissionCollector::azGuard($target)) {
                $errors[] = $this->error('W10', "AzGuard call in transaction: $target", $file, (int) $edge['line']);
            }
            foreach ($modules as $module) {
                if (($edge['owner'] ?? null) === null || $edge['owner'] === $module['id'] || ! str_starts_with($target, $module['namespace'].'\\')) {
                    continue;
                }
                $port = explode('::', $target, 2)[0];
                $valid = false;
                foreach ($allowed as $entry) {
                    if ($entry['caller'] === $edge['owner'] && $entry['callee'] === $module['id'] && $entry['port'] === $port
                        && ! str_contains($file, '/modules/verticals/') && is_file(ROOT.'/'.$entry['path'])
                        && preg_match('/#\[\s*(?:[A-Za-z0-9_\\\\]+\\\\)?InTransactionPort\b/', (string) file_get_contents(ROOT.'/'.$entry['path'])) === 1) {
                        $valid = true;
                    }
                }
                if (! $valid) {
                    $errors[] = $this->error('W12', "Foreign module call in transaction: $target", $file, (int) $edge['line']);
                }
            }
        }

        return $errors;
    }

    /**
     * Checks table ownership:
     * 1. Exact `schema.table` match in `data-ownership.json` inventory (`key_tables`) is authoritative.
     * 2. Fallback checks schema ownership + strict `ownsTableStrict()` prefix/table check.
     *
     * @param ?array<string, mixed> $module
     * @param list<array<string, mixed>> $inventory
     */
    public function ownsTable(?array $module, string $table, array $inventory): bool
    {
        if ($module === null || $table === '<dynamic>' || $table === '') {
            return false;
        }
        $parts = explode('.', $table);
        $name = (string) array_pop($parts);
        $schema = $parts[0] ?? null;

        // 1. Exact inventory match takes precedence
        $owned = array_values(array_filter(
            $inventory,
            static fn (array $row): bool => ($schema === null || $row['schema'] === $schema)
                && in_array($name, $row['key_tables'] ?? [], true),
        ));
        if ($owned !== []) {
            return count($owned) === 1
                && in_array($module['id'], $owned[0]['owner_modules'] ?? [], true)
                && in_array($owned[0]['schema'], $module['owns_schemas'] ?? [], true);
        }

        // 2. Schema + strict prefix ownership
        if ($schema !== null && ! in_array($schema, $module['owns_schemas'] ?? [], true)) {
            return false;
        }

        foreach ($module['owns_prefixes'] ?? [] as $prefix) {
            if (is_string($prefix) && self::ownsTableStrict($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Central host migrations declare exact table access alongside the control-plane inventory.
     *
     * @param array<string, mixed> $controlPlane
     * @param array<string, array<string, mixed>> $modulesById
     * @return array<string, array<string, true>>
     */
    public function centralMigrationTables(string $file, string $root, array $controlPlane, array $modulesById): array
    {
        if (! str_starts_with($file, $root.'/apps/central/database/migrations/')) {
            return [];
        }
        $relative = substr($file, strlen($root) + 1);
        $declared = $controlPlane['migration_table_access'][$relative] ?? [];
        if ($declared === [] || realpath($file) !== $file || ! is_file($file)) {
            return [];
        }

        $inventory = $controlPlane['schemas'];
        $schemas = array_column($inventory, null, 'schema');
        $tables = [];
        foreach ($declared as $table) {
            if (preg_match('/\A([a-z_][a-z0-9_]*)\.[a-z_][a-z0-9_]*\z/', $table, $parts) !== 1) {
                continue;
            }

            $schema = $schemas[$parts[1]] ?? [];
            if (($schema['owner_cell'] ?? null) !== 'central') {
                continue;
            }

            foreach ($schema['owner_modules'] as $id) {
                $module = $modulesById[$id] ?? null;
                if (($module['cell'] ?? null) === 'central' && $this->ownsTable($module, $table, $inventory)) {
                    $tables['central'][$table] = true;
                    break;
                }
            }
        }

        return $tables;
    }

    /**
     * Tenant app migrations have a registered cell and target schemas for every verified source revision.
     *
     * @param array<string, list<array<string, mixed>>> $migrationsByPath
     * @param list<array<string, mixed>> $schemas
     * @param array<string, array<string, mixed>> $modulesById
     * @return array<string, array<string, true>> cell => qualified tables
     */
    public static function registeredMigrationTables(
        string $file,
        string $root,
        array $migrationsByPath,
        array $schemas,
        array $modulesById,
    ): array {
        $relative = str_starts_with($file, $root.'/') ? substr($file, strlen($root) + 1) : $file;
        $entries = $migrationsByPath[$relative] ?? [];
        $original = ManifestValidator::originalPath($relative);
        if (count($entries) !== 1 || preg_match('~\Aapps/(crm|files|messenger|feed|ai)/database/migrations/(?:mod/|integration/)?[^/]+\.php\z~', $original, $match) !== 1) {
            return [];
        }
        $entry = $entries[0];
        $cell = $match[1];
        $absolute = $root.'/'.$relative;
        if (($entry['path'] ?? null) !== $relative || ($entry['cell'] ?? null) !== $cell || ! is_array($entry['target_schemas'] ?? null)
            || ! is_string($entry['checksum_sha256'] ?? null) || realpath($absolute) !== $absolute
            || ! is_file($absolute) || hash_file('sha256', $absolute) !== $entry['checksum_sha256']) {
            return [];
        }

        $tables = [];
        foreach ($schemas as $schema) {
            $name = $schema['schema'];
            if (($schema['owner_cell'] ?? null) !== $cell || ! in_array($name, $entry['target_schemas'], true)) {
                continue;
            }
            foreach ($schema['owner_modules'] ?? [] as $id) {
                $module = $modulesById[$id] ?? [];
                if (($module['cell'] ?? null) !== $cell || ! in_array($name, $module['owns_schemas'] ?? [], true)) {
                    continue;
                }
                foreach ($schema['key_tables'] ?? [] as $table) {
                    if (is_string($table) && preg_match('/\A[a-z_][a-z0-9_]*\z/', $table) === 1) {
                        $tables[$cell][$name.'.'.$table] = true;
                    }
                }
                break;
            }
        }

        return $tables;
    }

    /**
     * @param list<string> $created
     * @param list<array<string, mixed>> $exceptions
     * @param list<string> $tenantSchemas
     * @param list<string> $weakenings
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function migrationIssues(string $sql, array $created, array $exceptions, array $tenantSchemas, array $weakenings, string $file): array
    {
        $errors = [];

        foreach (array_unique($weakenings) as $weakening) {
            if (in_array($weakening, ['DISABLE_RLS', 'NO_FORCE_RLS', 'BYPASSRLS', 'DROP_POLICY'], true)) {
                $errors[] = $this->error('W12', "Migration/schema weakens RLS posture ($weakening)", $file);
            }
        }

        $identifier = '[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?';
        $stripped = (string) preg_replace('~/\*.*?\*/|--[^\r\n]*~s', '', $sql);
        $stripped = str_replace('"', '', $stripped);
        preg_match_all('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?('.$identifier.')/i', $stripped, $matches);

        foreach (array_unique(array_merge($created, $matches[1])) as $table) {
            if ($table === '' || $table === '<dynamic>') {
                continue;
            }
            $table = strtolower($table);
            [$schema, $name] = str_contains($table, '.') ? explode('.', $table, 2) : ['', $table];
            if ($schema !== '' && ! in_array($schema, $tenantSchemas, true) && ! str_contains($file, '/modules/verticals/')) {
                continue;
            }
            $enable = $force = true;
            foreach ($exceptions as $exception) {
                if ($exception['schema'] === $schema && fnmatch((string) $exception['table_pattern'], $name)) {
                    $enable = (bool) $exception['enable_rls'];
                    $force = (bool) $exception['force_rls'];
                    break;
                }
            }
            $quoted = preg_quote($table, '/');
            $policySql = [];
            foreach (['ENABLE' => $enable, 'FORCE' => $force] as $verb => $required) {
                if ($required && preg_match('/\bALTER\s+TABLE\s+(?:ONLY\s+)?'.$quoted.'\s+'.$verb.'\s+ROW\s+LEVEL\s+SECURITY\b/i', $stripped) !== 1) {
                    $errors[] = $this->error('W12', "$table lacks $verb ROW LEVEL SECURITY", $file);
                }
            }
            if (! $force) {
                continue;
            }
            if (preg_match('/\bALTER\s+TABLE\s+(?:ONLY\s+)?'.$quoted.'\s+(?:DISABLE|NO\s+FORCE)\s+ROW\s+LEVEL\s+SECURITY\b/i', $stripped) === 1) {
                $errors[] = $this->error('W12', "$table weakens RLS posture", $file);
            }
            preg_match_all('/\bCREATE\s+POLICY\s+\w+\s+ON\s+'.$quoted.'\s+([^;]+)/i', $stripped, $policySql);
            foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $command) {
                $matching = array_filter($policySql[1], static fn (string $policy): bool => preg_match('/\bFOR\s+'.$command.'\b/i', $policy) === 1);
                if ($matching === [] || array_filter($matching, static fn (string $policy): bool =>
                    preg_match('/\(\s*SELECT\b[^;]*\bcurrent_setting\s*\(/i', $policy) !== 1) !== []) {
                    $errors[] = $this->error('W12', "$table lacks a command-specific $command InitPlan policy", $file);
                }
            }
            if (array_filter($policySql[1], static fn (string $policy): bool =>
                preg_match('/\bFOR\s+(?:SELECT|INSERT|UPDATE|DELETE)\b/i', $policy) !== 1) !== []) {
                $errors[] = $this->error('W12', "$table has an unscoped policy", $file);
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $root
     * @param array<string, true> $visited
     * @return list<string>
     */
    private static function mcpSchemaIssues(array $schema, array $root, array $visited = []): array
    {
        $errors = [];
        foreach (array_keys($schema['properties'] ?? []) as $key) {
            if (McpToolBindingCollector::forbidden((string) $key)) {
                $errors[] = (string) $key;
            }
        }
        $types = array_filter((array) ($schema['type'] ?? []), 'is_string');
        if (array_intersect(['number', 'float'], $types) !== [] || in_array($schema['format'] ?? null, ['float', 'double'], true)) {
            $errors[] = 'float';
        }
        if (array_key_exists('$ref', $schema)) {
            $ref = $schema['$ref'];
            if (! is_string($ref) || ! str_starts_with($ref, '#/')) {
                $errors[] = 'non-local schema reference';
            } elseif (! isset($visited[$ref])) {
                $target = $root;
                foreach (explode('/', substr(rawurldecode($ref), 2)) as $key) {
                    $target = is_array($target) ? ($target[str_replace(['~1', '~0'], ['/', '~'], $key)] ?? null) : null;
                }
                $errors = array_merge(
                    $errors,
                    is_array($target) ? self::mcpSchemaIssues($target, $root, $visited + [$ref => true]) : ['unresolved schema reference'],
                );
            }
        }
        foreach ($schema as $keyword => $child) {
            if (! is_array($child)) {
                continue;
            }
            // In a schema map, keys such as "$ref" are names. Only the values are schemas.
            $isMap = in_array($keyword, ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'], true);
            foreach ($isMap ? $child : [$child] as $subschema) {
                if (is_array($subschema)) {
                    $errors = array_merge($errors, self::mcpSchemaIssues($subschema, $root, $visited));
                }
            }
        }

        return $errors;
    }

    /**
     * A standalone JSON Schema is its own reference root. In an MCP catalog each
     * descriptor embeds independent input and output schemas with their own $defs.
     *
     * @param array<array-key, mixed> $document
     * @return list<string>
     */
    public static function mcpContractIssues(array $document): array
    {
        if (array_key_exists('input_schema', $document)) {
            $tools = [$document];
        } elseif (array_key_exists('tools', $document)) {
            $tools = $document['tools'];
        } elseif (array_is_list($document)) {
            $tools = $document;
        } else {
            return self::mcpSchemaIssues($document, $document);
        }
        if (! is_array($tools) || ! array_is_list($tools)) {
            return ['tools must be a list of descriptors'];
        }

        $issues = [];
        foreach ($tools as $index => $tool) {
            if (! is_array($tool) || ! is_array($tool['input_schema'] ?? null)) {
                $issues[] = sprintf('tools[%d] lacks an input schema', $index);
                continue;
            }
            foreach (['input_schema', 'output_schema'] as $field) {
                if (! array_key_exists($field, $tool)) {
                    continue;
                }
                $schema = $tool[$field];
                $schemaIssues = is_array($schema) ? self::mcpSchemaIssues($schema, $schema) : ['invalid schema'];
                foreach (array_unique($schemaIssues) as $issue) {
                    $issues[] = sprintf('tools[%d].%s: %s', $index, $field, $issue);
                }
            }
        }

        return $issues;
    }

    /** @return array{feature_key: array<string, true>, quota_key: array<string, true>, app_slot: array<string, true>} */
    private static function tariffGateKeys(): array
    {
        $legacy = json(ROOT.'/architecture/manifests/tariff-catalog.json');
        $features = array_fill_keys(array_column($legacy['features'], 'key'), true);
        $quotas = array_fill_keys(array_column($legacy['limits'], 'key'), true);
        $slots = array_fill_keys(array_column($legacy['slots'], 'slot'), true);

        // The published v2 catalog stores SKU slots on components and snapshot keys on their editions.
        foreach (json(ROOT.'/architecture/catalogs/tariff-catalog.v2.json')['components'] as $component) {
            $slots[$component['slot_key']] = true;
            foreach ($component['editions'] as $edition) {
                $features += array_fill_keys(array_keys($edition['features'] ?? []), true);
                $quotas += array_fill_keys(array_keys($edition['limits'] ?? []), true);
            }
        }

        return ['feature_key' => $features, 'quota_key' => $quotas, 'app_slot' => $slots];
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $errors = [];
        $resolver = ManifestPathResolver::default();
        $allCells = $resolver->allCells();
        $moduleRows = array_column(modules(), null, 'id');
        $allowed = json(ROOT.'/architecture/manifests/in-tx-allowlist.json')['entries'];
        $ownership = json(ROOT.'/architecture/manifests/data-ownership.json')['planes'];
        $tenantSchemas = array_merge(['public'], array_column($ownership['tenant_plane']['schemas'], 'schema'));
        $inventory = array_values(array_merge($ownership['tenant_plane']['schemas'], $ownership['control_plane']['schemas']));
        $exceptions = json(ROOT.'/architecture/manifests/rls-exceptions.json')['exceptions'];
        $tariffKeys = self::tariffGateKeys();

        // 1. TariffGateCollector
        $tariffHandlers = [];
        foreach ($node->get(TariffGateCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                $valid = true;
                foreach ($tariffKeys as $field => $knownKeys) {
                    $key = $fact[$field] ?? null;
                    if ($key === null || isset($knownKeys[$key])) {
                        continue;
                    }
                    // SignedTariffGate::requireFeature/hasFeature also accept a published slot.
                    if ($field === 'feature_key' && $fact['kind'] === 'tariff_call' && isset($tariffKeys['app_slot'][$key])) {
                        continue;
                    }
                    $valid = false;
                    $errors[] = $this->error('W10', 'Invalid TariffGate key: '.$key, (string) $file, (int) ($fact['line'] ?? 1));
                }
                if ($valid && isset($fact['handler'])) {
                    $tariffHandlers[$fact['handler']][$fact['method'] ?? '*'] = true;
                }
            }
        }

        // 2. AzGuardPermissionCollector
        $checks = [];
        foreach ($node->get(AzGuardPermissionCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (isset($fact['handler'], $fact['method'])) {
                    $handlerTariff = $tariffHandlers[$fact['handler']] ?? [];
                    $valid = (bool) ($fact['exempt'] ?? false)
                        || ((bool) ($fact['authorized'] ?? false) && (
                            isset($handlerTariff[$fact['method']])
                            || isset($handlerTariff['*'])
                        ));
                    $checks[$fact['handler']][$fact['method']] = $valid;
                    if (($fact['mutating'] ?? false) && ! $valid) {
                        $errors[] = $this->error('W10', 'Mutating handler lacks AzGuard or a valid tariff gate', (string) $file, (int) ($fact['line'] ?? 1));
                    }
                }
                if (str_ends_with(strtolower((string) ($fact['target'] ?? '')), '::deny')
                    && preg_match('/\A[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/', (string) ($fact['key'] ?? '')) !== 1) {
                    $errors[] = $this->error('W10', 'AzGuard deny code must be snake_case', (string) $file, (int) ($fact['line'] ?? 1));
                }
            }
        }

        // 3. WireHandlerBindingCollector
        foreach ($node->get(WireHandlerBindingCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (in_array($fact['method'] ?? '', ['POST', 'PATCH', 'PUT', 'DELETE'], true)
                    && ($fact['kind'] ?? '') !== 'async_consumer'
                    && isset($fact['action'])
                    && ! ($checks[$fact['handler'] ?? ''][$fact['action']] ?? false)) {
                    $errors[] = $this->error('W10', 'Mutating route lacks verified authorization and tariff policy', (string) $file, (int) ($fact['line'] ?? 1));
                }
            }
        }

        // 4. McpToolBindingCollector
        foreach ($node->get(McpToolBindingCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                foreach ($fact['violations'] ?? [] as $issue) {
                    $errors[] = $this->error('W9', "Forbidden MCP boundary type or key: $issue", (string) $file, (int) ($fact['line'] ?? 1));
                }
            }
        }
        if (is_dir(ROOT.'/contracts')) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOT.'/contracts', \FilesystemIterator::SKIP_DOTS)) as $contractFile) {
                if (! $contractFile->isFile() || $contractFile->getExtension() !== 'json' || ! str_contains(strtolower($contractFile->getPathname()), 'mcp')) {
                    continue;
                }
                $document = json($contractFile->getPathname());
                foreach (array_unique(self::mcpContractIssues($document)) as $issue) {
                    $errors[] = $this->error('W9', "Forbidden MCP schema type or key: $issue", $contractFile->getPathname());
                }
            }
        }

        // 5. CallEdgeCollector
        foreach ($node->get(CallEdgeCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (($fact['kind'] ?? null) === 'file_seen') {
                    continue;
                }
                array_push($errors, ...$this->transactionIssues($fact, (string) $file, $moduleRows, $allowed));
            }
        }

        // 6. SqlTableAccessCollector (replaces EloquentTableAccessCollector)
        $migrationsByPath = [];
        $tenantMigrations = (new ManifestValidator())->validateFromWorkspace($resolver->repoRoot());
        foreach ($tenantMigrations['migrations'] as $entry) {
            foreach (ManifestValidator::migrationSources($entry) as $path => $digest) {
                $migrationsByPath[$path][] = ['path' => $path, 'checksum_sha256' => $digest] + $entry;
            }
        }
        foreach ($node->get(SqlTableAccessCollector::class) as $file => $facts) {
            $migrationTables = self::registeredMigrationTables((string) $file, $resolver->repoRoot(), $migrationsByPath,
                $ownership['tenant_plane']['schemas'], $moduleRows)
                + $this->centralMigrationTables((string) $file, $resolver->repoRoot(), $ownership['control_plane'], $moduleRows);
            foreach ($facts as $fact) {
                $ownerModule = $moduleRows[$fact['owner'] ?? ''] ?? null;
                if (($fact['dynamic_sql_unverifiable'] ?? false) === true) {
                    $errors[] = $this->error('W11', 'Unowned or unresolved table <dynamic> (fail-closed dynamic SQL)', (string) $file, (int) ($fact['line'] ?? 1));

                    continue;
                }
                $tables = $fact['tables'] ?? [];
                if ($tables === [] && isset($fact['table'])) {
                    $tables = [['schema' => null, 'table' => (string) $fact['table'], 'access' => 'WRITE']];
                }
                foreach ($tables as $ref) {
                    $qualified = ($ref['schema'] !== null && $ref['schema'] !== '' ? $ref['schema'].'.' : '').$ref['table'];
                    if ($qualified === 'public.tenant_binding'
                        && ($ref['access'] ?? '') === 'READ'
                        && str_ends_with(str_replace('\\', '/', (string) $file), '/modules/box/ControlPlane/src/TenantBindingVerifier.php')) {
                        continue;
                    }
                    if (! isset($migrationTables[$fact['cell'] ?? ''][$qualified]) && ! $this->ownsTable($ownerModule, $qualified, $inventory)) {
                        $errors[] = $this->error('W11', 'Unowned or unresolved table '.$qualified, (string) $file, (int) ($fact['line'] ?? 1));
                    }
                }
            }
        }

        // 7. RlsMigrationCollector
        foreach ($node->get(RlsMigrationCollector::class) as $file => $facts) {
            if (! str_contains((string) $file, '/central/')) {
                $allWeakenings = [];
                foreach ($facts as $fact) {
                    foreach ($fact['weakenings'] ?? [] as $w) {
                        $allWeakenings[] = (string) $w;
                    }
                }
                array_push($errors, ...$this->migrationIssues(
                    implode("\n", array_filter(array_column($facts, 'sql'), 'is_string')),
                    array_values(array_filter(array_column($facts, 'create'), 'is_string')),
                    $exceptions,
                    $tenantSchemas,
                    $allWeakenings,
                    (string) $file,
                ));
            }
        }

        // 8. ContainerPortBindingCollector (foreign module bindings & mutable singleton request state)
        foreach ($node->get(ContainerPortBindingCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (($fact['foreign_module_binding'] ?? false) === true) {
                    $errors[] = $this->error(
                        'W8',
                        sprintf('Module %s binds foreign module %s port %s', (string) $fact['owner'], (string) $fact['port_owner'], (string) $fact['port']),
                        (string) $file,
                        (int) ($fact['line'] ?? 1),
                    );
                }
                if (($fact['mutable_request_state'] ?? false) === true) {
                    $errors[] = $this->error(
                        'W12',
                        sprintf(
                            'Singleton binding %s holds mutable request/tenant state (%s)',
                            (string) ($fact['implementation'] ?? $fact['port']),
                            implode(', ', $fact['mutable_state_properties'] ?? []),
                        ),
                        (string) $file,
                        (int) ($fact['line'] ?? 1),
                    );
                }
            }
        }

        // 9. Guarded multi-cell AST facts export (Issue #15659 protection)
        $outDir = getenv('FLEXCRM_AST_OUT_DIR');
        $singleCell = getenv('FLEXCRM_AST_CELL');
        if ($errors === [] && is_string($outDir) && $outDir !== '' && ($singleCell === false || $singleCell === '')) {
            self::exportFactsIfPermitted($node, $outDir, $allCells);
        }

        return $errors;
    }
}
