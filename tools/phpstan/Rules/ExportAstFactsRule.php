<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

require_once __DIR__.'/../../bin/workspace';
$analysisAutoload = getenv('FLEXCRM_ANALYSIS_AUTOLOAD');
if (is_string($analysisAutoload) && $analysisAutoload !== '') {
    require_once $analysisAutoload;
}

foreach (glob(__DIR__.'/../Collectors/*Collector.php') as $collectorFile) {
    require_once $collectorFile;
}
require_once __DIR__.'/../Formatter/AstFactsErrorFormatter.php';

use function FlexCrm\Gate\json;
use function FlexCrm\Gate\modules;

use const FlexCrm\Gate\ROOT;

/** @implements Rule<CollectedDataNode> */
final class ExportAstFactsRule implements Rule
{
    public const COLLECTORS = [
        WireHandlerBindingCollector::class => 'wire_handler_bindings',
        ContainerPortBindingCollector::class => 'container_port_bindings',
        EloquentTableAccessCollector::class => 'eloquent_table_access',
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

    private function error(string $gate, string $message, string $file, int $line = 1): object
    {
        return RuleErrorBuilder::message("$gate $message")->file($file)->line($line)
            ->identifier('flexcrm.'.strtolower($gate))->nonIgnorable()->build();
    }

    private function transactionIssues(array $fact, string $file, array $modules, array $allowed): array
    {
        $errors = [];
        if (($fact['unresolved_callback'] ?? false) && ($fact['owner'] ?? null) !== null) {
            $errors[] = $this->error('W4', 'Transaction callback cannot be audited', $file, $fact['line']);
        }
        foreach ($fact['transaction_edges'] ?? [] as $edge) {
            $target = $edge['target'];
            if (preg_match('/(?:WireClient|Http|PendingRequest|ClientInterface|S3Client|ClamAv|CurlWireTransport|Redis|RemoteCustodyTransportInterface|Storage)::|^(?:curl_exec|file_get_contents|file_put_contents|fopen|fsockopen|stream_socket_client)$/i', $target) === 1) {
                $errors[] = $this->error('W4', "I/O in transaction: $target", $file, $edge['line']);
            }
            if (AzGuardPermissionCollector::azGuard($target)) {
                $errors[] = $this->error('W10', "AzGuard call in transaction: $target", $file, $edge['line']);
            }
            foreach ($modules as $module) {
                if ($edge['owner'] === null || $edge['owner'] === $module['id'] || !str_starts_with($target, $module['namespace'].'\\')) {
                    continue;
                }
                $port = explode('::', $target, 2)[0];
                $valid = false;
                foreach ($allowed as $entry) {
                    if ($entry['caller'] === $edge['owner'] && $entry['callee'] === $module['id'] && $entry['port'] === $port
                        && !str_contains($file, '/modules/verticals/') && is_file(ROOT.'/'.$entry['path'])
                        && preg_match('/#\[\s*(?:[A-Za-z0-9_\\\\]+\\\\)?InTransactionPort\b/', file_get_contents(ROOT.'/'.$entry['path'])) === 1) {
                        $valid = true;
                    }
                }
                if (!$valid) {
                    $errors[] = $this->error('W12', "Foreign module call in transaction: $target", $file, $edge['line']);
                }
            }
        }
        return $errors;
    }

    private function ownsTable(?array $module, string $table, array $inventory): bool
    {
        if ($module === null || $table === '<dynamic>') {
            return false;
        }
        $parts = explode('.', $table);
        $name = array_pop($parts);
        $schema = $parts[0] ?? null;
        $owned = array_values(array_filter($inventory, static fn (array $row): bool =>
            ($schema === null || $row['schema'] === $schema) && in_array($name, $row['key_tables'] ?? [], true)));
        if ($owned !== []) {
            return count($owned) === 1 && in_array($module['id'], $owned[0]['owner_modules'], true)
                && in_array($owned[0]['schema'], $module['owns_schemas'], true)
                && $this->ownsPrefix($module, $name);
        }
        return ($schema === null || in_array($schema, $module['owns_schemas'], true)) && $this->ownsPrefix($module, $name);
    }

    private function ownsPrefix(array $module, string $name): bool
    {
        foreach ($module['owns_prefixes'] as $prefix) {
            if ($name === $prefix || (str_ends_with($prefix, '_') && str_starts_with($name, $prefix))) {
                return true;
            }
        }
        return false;
    }

    private function migrationIssues(string $sql, array $created, array $exceptions, array $tenantSchemas, string $file): array
    {
        $errors = [];
        $identifier = '[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?';
        $sql = preg_replace('~/\*.*?\*/|--[^\r\n]*~s', '', $sql);
        $sql = str_replace('"', '', $sql);
        preg_match_all('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?('.$identifier.')/i', $sql, $matches);
        foreach (array_unique(array_merge($created, $matches[1])) as $table) {
            $table = strtolower($table);
            [$schema, $name] = str_contains($table, '.') ? explode('.', $table, 2) : ['', $table];
            if ($schema !== '' && !in_array($schema, $tenantSchemas, true) && !str_contains($file, '/modules/verticals/')) {
                continue;
            }
            $enable = $force = true;
            foreach ($exceptions as $exception) {
                if ($exception['schema'] === $schema && fnmatch($exception['table_pattern'], $name)) {
                    $enable = $exception['enable_rls'];
                    $force = $exception['force_rls'];
                    break;
                }
            }
            $quoted = preg_quote($table, '/');
            $policySql = [];
            foreach (['ENABLE' => $enable, 'FORCE' => $force] as $verb => $required) {
                if ($required && preg_match('/\bALTER\s+TABLE\s+(?:ONLY\s+)?'.$quoted.'\s+'.$verb.'\s+ROW\s+LEVEL\s+SECURITY\b/i', $sql) !== 1) {
                    $errors[] = $this->error('W12', "$table lacks $verb ROW LEVEL SECURITY", $file);
                }
            }
            if (!$force) {
                continue;
            }
            if (preg_match('/\bALTER\s+TABLE\s+(?:ONLY\s+)?'.$quoted.'\s+(?:DISABLE|NO\s+FORCE)\s+ROW\s+LEVEL\s+SECURITY\b/i', $sql)) {
                $errors[] = $this->error('W12', "$table weakens RLS posture", $file);
            }
            preg_match_all('/\bCREATE\s+POLICY\s+\w+\s+ON\s+'.$quoted.'\s+([^;]+)/i', $sql, $policySql);
            foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $command) {
                $matching = array_filter($policySql[1], static fn (string $policy): bool => preg_match('/\bFOR\s+'.$command.'\b/i', $policy) === 1);
                if ($matching === [] || array_filter($matching, static fn (string $policy): bool =>
                    preg_match('/\(\s*SELECT\b[^;]*\bcurrent_setting\s*\(/i', $policy) !== 1)) {
                    $errors[] = $this->error('W12', "$table lacks a command-specific $command InitPlan policy", $file);
                }
            }
            if (array_filter($policySql[1], static fn (string $policy): bool =>
                preg_match('/\bFOR\s+(?:SELECT|INSERT|UPDATE|DELETE)\b/i', $policy) !== 1)) {
                $errors[] = $this->error('W12', "$table has an unscoped policy", $file);
            }
        }
        return $errors;
    }

    private function mcpSchemaIssues(array $schema, array $root, array $visited = []): array
    {
        $errors = [];
        foreach (array_keys($schema['properties'] ?? []) as $key) {
            if (McpToolBindingCollector::forbidden((string) $key)) {
                $errors[] = $key;
            }
        }
        $types = array_filter((array) ($schema['type'] ?? []), 'is_string');
        if (array_intersect(['number', 'float'], $types) || in_array($schema['format'] ?? null, ['float', 'double'], true)) {
            $errors[] = 'float';
        }
        if (isset($schema['$ref'])) {
            $ref = $schema['$ref'];
            if (!is_string($ref) || !str_starts_with($ref, '#/')) {
                $errors[] = 'non-local schema reference';
            } elseif (!isset($visited[$ref])) {
                $target = $root;
                foreach (explode('/', substr(rawurldecode($ref), 2)) as $key) {
                    $target = $target[str_replace(['~1', '~0'], ['/', '~'], $key)] ?? null;
                }
                $errors = array_merge($errors, is_array($target)
                    ? $this->mcpSchemaIssues($target, $root, $visited + [$ref => true]) : ['unresolved schema reference']);
            }
        }
        foreach ($schema as $child) {
            if (is_array($child)) {
                $errors = array_merge($errors, $this->mcpSchemaIssues($child, $root, $visited));
            }
        }
        return $errors;
    }

    public function processNode(Node $node, \PHPStan\Analyser\Scope $scope): array
    {
        $errors = [];
        $moduleRows = array_column(modules(), null, 'id');
        $allowed = json(ROOT.'/architecture/manifests/in-tx-allowlist.json')['entries'];
        $ownership = json(ROOT.'/architecture/manifests/data-ownership.json')['planes'];
        $tenantSchemas = array_merge(['public'], array_column($ownership['tenant_plane']['schemas'], 'schema'));
        $inventory = array_merge($ownership['tenant_plane']['schemas'], $ownership['control_plane']['schemas']);
        $exceptions = json(ROOT.'/architecture/manifests/rls-exceptions.json')['exceptions'];
        $tariff = json(ROOT.'/architecture/manifests/tariff-catalog.json');
        $keys = array_merge(array_column($tariff['features'], 'key'), array_column($tariff['limits'], 'key'), array_column($tariff['slots'], 'slot'));
        $tariffHandlers = [];
        foreach ($node->get(TariffGateCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (!in_array($fact['key'], $keys, true)) {
                    $errors[] = $this->error('W10', 'Invalid TariffGate key', $file, $fact['line']);
                } elseif (isset($fact['handler'])) {
                    $tariffHandlers[$fact['handler']][$fact['method'] ?? '*'] = true;
                }
            }
        }
        $checks = [];
        foreach ($node->get(AzGuardPermissionCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (isset($fact['handler'], $fact['method'])) {
                    $tariff = $tariffHandlers[$fact['handler']] ?? [];
                    $valid = $fact['exempt'] || ($fact['authorized'] && (in_array($fact['entitlement'], $keys, true)
                        || isset($tariff[$fact['method']]) || isset($tariff['*'])));
                    $checks[$fact['handler']][$fact['method']] = $valid;
                    if ($fact['mutating'] && !$valid) {
                        $errors[] = $this->error('W10', 'Mutating handler lacks AzGuard or a valid tariff gate', $file, $fact['line']);
                    }
                }
                if (str_ends_with(strtolower($fact['target'] ?? ''), '::deny')
                    && preg_match('/\A[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/', $fact['key'] ?? '') !== 1) {
                    $errors[] = $this->error('W10', 'AzGuard deny code must be snake_case', $file, $fact['line']);
                }
            }
        }
        foreach ($node->get(WireHandlerBindingCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (in_array($fact['method'] ?? '', ['POST','PATCH','PUT','DELETE'], true)
                    && !($checks[$fact['handler'] ?? ''][$fact['action']] ?? false)) {
                    $errors[] = $this->error('W10', 'Mutating route lacks verified authorization and tariff policy', $file, $fact['line']);
                }
            }
        }
        foreach ($node->get(McpToolBindingCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                foreach ($fact['violations'] as $issue) {
                    $errors[] = $this->error('W9', "Forbidden MCP boundary type or key: $issue", $file, $fact['line']);
                }
            }
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOT.'/contracts', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'json' || !str_contains(strtolower($file->getPathname()), 'mcp')) {
                continue;
            }
            $document = json($file->getPathname());
            foreach (array_unique($this->mcpSchemaIssues($document, $document)) as $issue) {
                $errors[] = $this->error('W9', "Forbidden MCP schema type or key: $issue", $file->getPathname());
            }
        }
        foreach ($node->get(CallEdgeCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                array_push($errors, ...$this->transactionIssues($fact, $file, $moduleRows, $allowed));
            }
        }
        foreach ($node->get(EloquentTableAccessCollector::class) as $file => $facts) {
            foreach ($facts as $fact) {
                if (!$this->ownsTable($moduleRows[$fact['owner'] ?? ''] ?? null, $fact['table'], $inventory)) {
                    $errors[] = $this->error('W11', 'Unowned or unresolved table '.$fact['table'], $file, $fact['line']);
                }
            }
        }
        foreach ($node->get(RlsMigrationCollector::class) as $file => $facts) {
            if (!str_contains($file, '/control-plane/')) {
                array_push($errors, ...$this->migrationIssues(implode("\n", array_column($facts, 'sql')),
                    array_column($facts, 'create'), $exceptions, $tenantSchemas, $file));
            }
        }
        return $errors;
    }
}
