<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Lint;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Bijective identifier & architecture naming linter (ADR-N08, ADR-N09, ADR-N10,
 * CF-03, CF-04, CF-05, CF-07, CF-09, CF-10, CF-12).
 *
 * Supports:
 * - `--strict` mode (0 exemptions; enforced in Phase 04+)
 * - Default ratchet mode with explicit per-rule/per-path Phase 03–04 legacy debt
 *   registry bound to target cards (E3.1 / E4.3 / E4.4 / E4.5), ensuring zero
 *   new naming violations can enter the repository.
 */
final readonly class NamingLintRunner
{
    public const string RULE_INTERFACE_SUFFIX = 'NL-CF04-INTERFACE-SUFFIX';
    public const string RULE_SCENARIO_SUFFIX = 'NL-CF05-SCENARIO-SUFFIX';
    public const string RULE_WIRE_HEADER = 'NL-CF10-WIRE-HEADER';
    public const string RULE_PG_GUC = 'NL-CF07-PG-GUC';
    public const string RULE_MCP_NAME = 'NL-CF09-MCP-NAME';
    public const string RULE_COMPOSER_NAME = 'NL-CF03-COMPOSER-NAME';
    public const string RULE_MODULE_LAYOUT = 'NL-ADR08-MODULE-LAYOUT';

    public const string MCP_NAME_PATTERN = '/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/';

    /** @var list<string> */
    public const array BANNED_MCP_PREFIXES = ['soc_', 'comms_', 'tsk_', 'cns_', 'att_'];

    /** @var list<string> */
    public const array BANNED_PG_GUCS = [
        'app.tenant_id',
        'app.company_id',
        'app.current_actor_id',
        'app.account_id',
        'app.current_company_id',
        'app.actor_id',
        'app.company_mode',
        'app.visible_company_ids',
        'app.active_role_id',
        'app.fsm_guard_token',
        'app.sp_stage_guard_token',
    ];

    /** @var list<string> */
    public const array CANONICAL_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    /**
     * SDK marker contracts explicitly permitted by S02.5 §5.1.
     *
     * @var array<string, true>
     */
    private const array ALLOWED_SDK_CONTRACT_INTERFACES = [
        'modules/crm/Sdk/src/VerticalModuleContract.php' => true,
        'modules/crm/Sdk/src/FederatedModuleContract.php' => true,
        // Canonical K12/P12 bridge port isolating Sites from FlexCMS\Site (ModularBox adapter in P13).
        'modules/crm/Sites/src/Application/Ports/PublicSitePublisherPort.php' => true,
    ];

        /**
     * Exact file-pinned, count-capped Phase 03-04 legacy debt registry bound to target
     * refactor cards (E3.1 / E4.3 / E4.4 / E4.5). Any new violation in any file or exceeding
     * max_count fails immediately even outside --strict mode.
     *
     * @var array<string, array{target_card: string, max_count: int}>
     */
    public const array LEGACY_DEBT_REGISTRY = [
        'NL-ADR08-MODULE-LAYOUT|modules/audit' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-ADR08-MODULE-LAYOUT|modules/feed' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-ADR08-MODULE-LAYOUT|modules/messenger' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-ADR08-MODULE-LAYOUT|modules/notifications' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF07-PG-GUC|apps/crm/database/migrations/2026_04_02_000001_create_crm_requests_leads_deals_and_relations.php' => ['target_card' => 'E4.5', 'max_count' => 1],
        'NL-CF07-PG-GUC|apps/crm/database/migrations/2026_04_07_000001_create_dynamic_processes_and_approvals.php' => ['target_card' => 'E4.5', 'max_count' => 1],
    ];

    /**
     * Lints a full repository or fixture directory.
     *
     * @param ?list<string> $targetPaths Optional list of repo-relative files/dirs to scan
     * @param ?array<string, array{target_card: string, max_count: int}> $debtRegistry
     * @return array{
     *   ok: bool,
     *   strict: bool,
     *   scanned_files: int,
     *   violations: list<array{rule: string, path: string, line: int, message: string, symbol?: string}>,
     *   ratcheted: list<array{rule: string, path: string, line: int, message: string, target_card: string, symbol?: string}>,
     * }
     */
    #[\NoDiscard]
    public function run(
        string $rootDir,
        bool $strict = false,
        ?array $targetPaths = null,
        ?array $debtRegistry = null,
    ): array {
        $root = rtrim(realpath($rootDir) ?: $rootDir, '/');
        $activeDebt = $strict ? [] : ($debtRegistry ?? self::LEGACY_DEBT_REGISTRY);

        $allViolations = [];
        $scannedFiles = 0;

        // 1. Module layout check (ADR-N08): flat modules/<slug> directories vs 2-level modules/<cell>/<Module>
        if ($targetPaths === null) {
            foreach ($this->checkModuleLayout($root) as $layoutViolation) {
                $allViolations[] = $layoutViolation;
            }
        }

        // 2. Gather files to scan
        $roots = $targetPaths ?? ['packages', 'modules', 'apps', 'contracts'];
        $files = $this->collectFiles($root, $roots);

        foreach ($files as $relativePath) {
            $fullPath = $root.'/'.$relativePath;
            if (! is_file($fullPath) || ! is_readable($fullPath)) {
                continue;
            }
            $content = file_get_contents($fullPath);
            if (! is_string($content)) {
                continue;
            }
            ++$scannedFiles;

            foreach ($this->lintFileContent($relativePath, $content) as $violation) {
                $allViolations[] = $violation;
            }
        }

        // 3. Partition violations into active failures vs count-capped ratcheted legacy debt
        $failures = [];
        $ratcheted = [];
        /** @var array<string, int> $consumed */
        $consumed = [];

        foreach ($allViolations as $violation) {
            $key = $violation['rule'].'|'.$violation['path'];
            $entry = $activeDebt[$key] ?? null;
            if ($entry !== null) {
                $used = $consumed[$key] ?? 0;
                if ($used < $entry['max_count']) {
                    $consumed[$key] = $used + 1;
                    $ratcheted[] = $violation + ['target_card' => $entry['target_card']];

                    continue;
                }
            }
            $failures[] = $violation;
        }

        usort(
            $failures,
            static fn (array $a, array $b): int => [$a['path'], $a['line'], $a['rule'], $a['message']] <=> [$b['path'], $b['line'], $b['rule'], $b['message']],
        );
        usort(
            $ratcheted,
            static fn (array $a, array $b): int => [$a['path'], $a['line'], $a['rule'], $a['message']] <=> [$b['path'], $b['line'], $b['rule'], $b['message']],
        );

        return [
            'ok' => $failures === [],
            'strict' => $strict,
            'scanned_files' => $scannedFiles,
            'violations' => $failures,
            'ratcheted' => $ratcheted,
        ];
    }

    /**
     * Lints a single file's contents using its repo-relative path.
     *
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    #[\NoDiscard]
    public function lintFileContent(string $relativePath, string $content): array
    {
        $path = ltrim(str_replace('\\', '/', $relativePath), '/');
        $violations = [];

        if (str_ends_with($path, '/composer.json') || $path === 'composer.json') {
            return $this->lintComposerJson($path, $content);
        }

        if (str_ends_with($path, '.json') && str_contains(strtolower($path), 'mcp')) {
            return $this->lintMcpJson($path, $content);
        }

        if (str_ends_with($path, '.php')) {
            array_push($violations, ...$this->lintPhpContent($path, $content));
        }

        // Check Wire headers and PG GUC in PHP, SQL, YAML, and JSON contract files (skipping tests)
        if (! $this->isTestPath($path) && preg_match('/\.(?:php|sql|ya?ml|json)\z/i', $path) === 1) {
            array_push($violations, ...$this->lintWireHeaders($path, $content));
            array_push($violations, ...$this->lintPgGucs($path, $content));
        }

        return $violations;
    }

    /**
     * Validates an individual MCP tool name against CF-09.
     *
     * @return ?string Error message if invalid, or null when canonical
     */
    #[\NoDiscard]
    public function validateMcpToolName(string $name): ?string
    {
        if (str_contains($name, '.')) {
            return sprintf('MCP tool name "%s" must not contain dots (CF-09).', $name);
        }

        if (preg_match(self::MCP_NAME_PATTERN, $name) !== 1) {
            return sprintf(
                'MCP tool name "%s" must match ^(?!mcp__)[a-z][a-z0-9_]{2,63}$ (CF-09).',
                $name,
            );
        }

        foreach (self::BANNED_MCP_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return sprintf(
                    'MCP tool name "%s" uses banned cryptic prefix "%s" (CF-09).',
                    $name,
                    $prefix,
                );
            }
        }

        return null;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function checkModuleLayout(string $root): array
    {
        $modulesDir = $root.'/modules';
        if (! is_dir($modulesDir)) {
            return [];
        }

        $allowedTopDirs = array_fill_keys([...self::CANONICAL_CELLS, 'verticals', 'box'], true);
        $violations = [];
        $entries = scandir($modulesDir);
        if (! is_array($entries)) {
            return [];
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $modulesDir.'/'.$entry;
            if (! is_dir($full)) {
                continue;
            }
            $hasDirectSrc = is_dir($full.'/src');
            if (! isset($allowedTopDirs[$entry]) || $hasDirectSrc) {
                $violations[] = [
                    'rule' => self::RULE_MODULE_LAYOUT,
                    'path' => 'modules/'.$entry,
                    'line' => 1,
                    'message' => sprintf(
                        'Flat 1-level module directory "modules/%s" violates ADR-N08; move to 2-level "modules/<cell>/<Module>/".',
                        $entry,
                    ),
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintPhpContent(string $path, string $content): array
    {
        $violations = [];

        if ($this->isTestPath($path)) {
            return [];
        }

        $lines = preg_split('/\R/', $content) ?: [];

        // 1. CF-04: Interface suffixes (*Port / *Interface / *Contract) in modules/** (including modules/crm/Sdk/src/)
        $checkInterfaceSuffix = str_starts_with($path, 'modules/')
            && ! isset(self::ALLOWED_SDK_CONTRACT_INTERFACES[$path]);

        if ($checkInterfaceSuffix) {
            foreach ($lines as $idx => $lineText) {
                if (preg_match('/^\s*interface\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $lineText, $m) === 1) {
                    $iface = $m[1];
                    if (preg_match('/(?:Port|Interface|Contract)\z/', $iface) === 1) {
                        $violations[] = [
                            'rule' => self::RULE_INTERFACE_SUFFIX,
                            'path' => $path,
                            'line' => $idx + 1,
                            'symbol' => $iface,
                            'message' => sprintf(
                                'Interface "%s" uses forbidden suffix (*Port/*Interface/*Contract) under %s (CF-04); use a pure role name.',
                                $iface,
                                str_starts_with($path, 'modules/crm/Sdk/') ? 'modules/crm/Sdk/src' : 'modules/**',
                            ),
                        ];
                    }
                }
            }
        }

        // 2. CF-05: Scenario suffixes (*Operation, *CommandHandler, *QueryHandler) in modules/**/Application/**
        $isModuleApplication = str_starts_with($path, 'modules/') && str_contains($path, '/Application/');
        if ($isModuleApplication) {
            foreach ($lines as $idx => $lineText) {
                if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $lineText, $m) === 1) {
                    $className = $m[1];
                    if (preg_match('/(?:Operation|CommandHandler|QueryHandler)\z/', $className) === 1) {
                        $violations[] = [
                            'rule' => self::RULE_SCENARIO_SUFFIX,
                            'path' => $path,
                            'line' => $idx + 1,
                            'symbol' => $className,
                            'message' => sprintf(
                                'Application scenario class "%s" uses forbidden suffix (*Operation/*CommandHandler/*QueryHandler) (CF-05); use *Action, *Query, or *Service.',
                                $className,
                            ),
                        ];
                    }
                }
            }
        }

        // 3. CF-09: MCP tool names in #[ExposeMcp(...)] and #[McpTool(...)] attributes
        if (preg_match_all('/#\[\s*(?:\\\\?[A-Za-z0-9_\\\\]+\\\\)?(?:ExposeMcp|McpTool)\s*\(\s*(?:name\s*:\s*)?[\'"]([^\'"]+)[\'"]/', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$toolName, $offset]) {
                $err = $this->validateMcpToolName($toolName);
                if ($err !== null) {
                    $violations[] = [
                        'rule' => self::RULE_MCP_NAME,
                        'path' => $path,
                        'line' => substr_count(substr($content, 0, $offset), "\n") + 1,
                        'symbol' => $toolName,
                        'message' => $err,
                    ];
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintWireHeaders(string $path, string $content): array
    {
        $violations = [];
        // OpenAPI extensions (x-flexcrm-cell, x-flexcrm-implementation-status, x-flexcrm-tariff-slot, x-flexcrm-logical-tool) are not Wire HTTP headers.
        if (preg_match_all('/\b((?!(?-i:x-flexcrm-(?:cell|implementation-status|tariff-slot|logical-tool)\b))X-FlexCrm-[A-Za-z0-9-]+|X-Flex-Wire-[A-Za-z0-9-]+)\b/i', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$header, $offset]) {
                $violations[] = [
                    'rule' => self::RULE_WIRE_HEADER,
                    'path' => $path,
                    'line' => substr_count(substr($content, 0, $offset), "\n") + 1,
                    'symbol' => $header,
                    'message' => sprintf(
                        'Deprecated Wire header "%s" is forbidden (CF-10); use canonical "FlexCrm-*" without "X-".',
                        $header,
                    ),
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintPgGucs(string $path, string $content): array
    {
        $violations = [];
        $pattern = '/(?<![A-Za-z0-9_.])('
            .implode('|', array_map(static fn (string $g): string => preg_quote($g, '/'), self::BANNED_PG_GUCS))
            .')(?![A-Za-z0-9_])/';

        if (preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$guc, $offset]) {
                $violations[] = [
                    'rule' => self::RULE_PG_GUC,
                    'path' => $path,
                    'line' => substr_count(substr($content, 0, $offset), "\n") + 1,
                    'symbol' => $guc,
                    'message' => sprintf(
                        'Legacy PG GUC "%s" is forbidden (CF-07); use canonical "flexcrm.*" GUC registry.',
                        $guc,
                    ),
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintMcpJson(string $path, string $content): array
    {
        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            return [];
        }

        $violations = [];
        $tools = $decoded['tools'] ?? (array_is_list($decoded) ? $decoded : []);
        if (! is_array($tools)) {
            return [];
        }

        foreach ($tools as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }
            $err = $this->validateMcpToolName($name);
            if ($err !== null) {
                $pos = strpos($content, '"'.$name.'"');
                $line = $pos !== false ? substr_count(substr($content, 0, $pos), "\n") + 1 : 1;
                $violations[] = [
                    'rule' => self::RULE_MCP_NAME,
                    'path' => $path,
                    'line' => $line,
                    'symbol' => $name,
                    'message' => $err,
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintComposerJson(string $path, string $content): array
    {
        $decoded = json_decode($content, true);
        if (! is_array($decoded) || ! is_string($decoded['name'] ?? null)) {
            return [];
        }

        $name = $decoded['name'];
        $expectedDescription = null;
        $valid = true;

        if (preg_match('~\Apackages/([a-z0-9-]+)/composer\.json\z~', $path, $m) === 1) {
            $expected = 'flexcms/'.$m[1];
            $valid = $name === $expected;
            $expectedDescription = $expected;
        } elseif ($path === 'modules/crm/Sdk/composer.json') {
            $expected = 'flexcrm/crm-sdk';
            $valid = $name === $expected;
            $expectedDescription = $expected;
        } elseif (preg_match('~\Aapps/([a-z0-9-]+)/composer\.json\z~', $path, $m) === 1) {
            $expected = 'flexcrm/app-'.$m[1];
            $valid = $name === $expected;
            $expectedDescription = $expected;
        } elseif (preg_match('~\Amodules/verticals/[^/]+/composer\.json\z~', $path) === 1) {
            $valid = preg_match('/\Aflexcrm\/vertical-[a-z][a-z0-9-]*\z/', $name) === 1;
            $expectedDescription = 'flexcrm/vertical-<slug>';
        } elseif (preg_match('~\Amodules/box/[^/]+/composer\.json\z~', $path) === 1) {
            $valid = preg_match('/\Aflexcrm\/(?:mod|bridge)-[a-z][a-z0-9-]*\z/', $name) === 1;
            $expectedDescription = 'flexcrm/{mod|bridge}-<slug>';
        } elseif (preg_match('~\Amodules/(?:[^/]+/)?[^/]+/composer\.json\z~', $path) === 1) {
            $valid = preg_match('/\Aflexcrm\/mod-[a-z][a-z0-9-]*\z/', $name) === 1;
            $expectedDescription = 'flexcrm/mod-<slug>';
        }

        if ($valid) {
            return [];
        }

        $pos = strpos($content, '"name"');
        $line = $pos !== false ? substr_count(substr($content, 0, $pos), "\n") + 1 : 1;

        return [[
            'rule' => self::RULE_COMPOSER_NAME,
            'path' => $path,
            'line' => $line,
            'symbol' => $name,
            'message' => sprintf(
                'Composer package name "%s" violates CF-03; expected "%s".',
                $name,
                $expectedDescription,
            ),
        ]];
    }

    /**
     * @param list<string> $roots
     * @return list<string>
     */
    private function collectFiles(string $root, array $roots): array
    {
        $files = [];
        $ignoredDirs = ['vendor', '.private-vendor', 'node_modules', 'storage', '.git', '.build', 'generated'];

        foreach ($roots as $relRoot) {
            $relRoot = ltrim(str_replace('\\', '/', $relRoot), '/');
            $full = $root.'/'.$relRoot;
            if (is_file($full)) {
                $files[] = $relRoot;

                continue;
            }
            if (! is_dir($full)) {
                continue;
            }

            $dirIter = new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS);
            $filtered = new RecursiveCallbackFilterIterator(
                $dirIter,
                static function (SplFileInfo $entry) use ($ignoredDirs): bool {
                    if ($entry->isLink()) {
                        return false;
                    }
                    if ($entry->isDir()) {
                        return ! in_array($entry->getFilename(), $ignoredDirs, true);
                    }

                    return true;
                },
            );

            /** @var SplFileInfo $item */
            foreach (new RecursiveIteratorIterator($filtered) as $item) {
                if (! $item->isFile()) {
                    continue;
                }
                $abs = str_replace('\\', '/', $item->getPathname());
                $rel = str_starts_with($abs, $root.'/') ? substr($abs, strlen($root) + 1) : $abs;
                if (preg_match('/\.(?:php|sql|ya?ml|json)\z/i', $rel) === 1) {
                    $files[] = $rel;
                }
            }
        }

        sort($files, SORT_STRING);

        return array_values(array_unique($files));
    }

    private function isTestPath(string $path): bool
    {
        return str_contains('/'.$path, '/tests/') || str_ends_with($path, 'Test.php');
    }
}
