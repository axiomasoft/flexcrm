<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Console;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\PromptCacheCompiler;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\McpToolContributor;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubBindings;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;
use Throwable;

final class ExportFrozenMcpCatalogCommand extends Command
{
    protected $signature = 'mcp:catalog:export {--freeze} {--check} {--out=} {--catalog=} {--json}';

    protected $description = 'Freeze or verify the published M1 MCP contract catalog.';

    private const array PUBLICATIONS = [
        'central/mcp-tools.json' => null,
        'crm/mcp-tools.json' => null,
        'files/mcp-tools.json' => null,
        'messenger/mcp-tools.json' => null,
        'feed/mcp-tools.json' => null,
        'ai/mcp-tools.json' => null,
    ];

    public function handle(Application $app, JcsCanonicalizer $jcs, CanonicalJson $canonicalJson): int
    {
        try {
            $root = $app->basePath('../..');
            $rules = self::readJson($root.'/contracts/ai/mcp-schema-lint-rules.json');
            $cohorts = $app['config']->get('knowkit.mcp_bridge.role_cohorts');
            $tools = self::freeze(self::slotDescriptors($app), $root, $jcs, $rules, $cohorts);
            if ($this->getName() === 'mcp:catalog:lint') {
                return $this->lintCatalog($root, $tools, $cohorts, $rules, $canonicalJson);
            }

            $path = $this->option('out');
            $check = $this->option('check');
            if ($this->option('freeze') === $check || !is_string($path) || $path === '') {
                throw new RuntimeException('Provide exactly one of --freeze or --check, and an --out path.');
            }
            $bytes = self::encode($tools);
            if ($check) {
                if (!is_file($path) || file_get_contents($path) !== $bytes) {
                    throw new RuntimeException('Frozen MCP catalog drift at '.$path);
                }
                self::assertFrozenAiContracts($root, $jcs);
            } else {
                $this->writeAtomically($path, $bytes);
            }

            return self::SUCCESS;
        } catch (Throwable $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }
    }

    /** @return iterable<stdClass> */
    private static function slotDescriptors(Application $app): iterable
    {
        yield from McpHubBindings::descriptors($app);
        foreach ($app->tagged('flexcrm.ai.mcp_tool_contributors') as $contributor) {
            if (!$contributor instanceof McpToolContributor) {
                throw new RuntimeException('Invalid FlexCRM MCP slot contributor.');
            }
            yield from $contributor->descriptors();
        }
    }

    /**
     * @param iterable<stdClass> $descriptors
     * @param array<string, list<string>> $cohorts
     * @return list<stdClass>
     */
    public static function freeze(iterable $descriptors, string $root, JcsCanonicalizer $jcs, stdClass $rules, array $cohorts): array
    {
        $sources = [];
        foreach ($descriptors as $tool) {
            if (isset($sources[$tool->name])) {
                throw new RuntimeException('Duplicate MCP slot tool '.$tool->name);
            }
            $sources[$tool->name] = $tool;
        }
        $publishedNames = [];
        foreach (self::PUBLICATIONS as $path => $key) {
            $publication = self::readJson($root.'/contracts/'.$path, $jcs);
            $published = match (true) {
                $key === null && $publication instanceof stdClass && isset($publication->tools) && is_array($publication->tools) => $publication->tools,
                $key === null => $publication,
                default => $publication->{$key},
            };
            if (!is_array($published) || $published === []) {
                throw new RuntimeException('Empty MCP publication '.$path);
            }
            foreach ($published as $tool) {
                if (isset($publishedNames[$tool->name])) {
                    throw new RuntimeException('Duplicate published MCP tool '.$tool->name);
                }
                $publishedNames[$tool->name] = true;
                if (isset($sources[$tool->name]) && self::canonical($sources[$tool->name], $jcs) !== self::canonical($tool, $jcs)) {
                    throw new RuntimeException('MCP slot disagrees with publication for '.$tool->name);
                }
                $sources[$tool->name] = $tool;
            }
        }

        $pinned = array_merge($rules->meta_tools, ...array_values($cohorts));
        $tools = [];
        foreach ($sources as $tool) {
            $frozen = self::normalize($tool, $rules, $pinned, $jcs);
            if (isset($tools[$frozen->wire_name])) {
                throw new RuntimeException('Duplicate MCP wire name '.$frozen->wire_name);
            }
            $tools[$frozen->wire_name] = $frozen;
        }
        ksort($tools, SORT_STRING);

        return array_values($tools);
    }

    /** @param list<string> $pinned */
    private static function normalize(stdClass $tool, stdClass $rules, array $pinned, JcsCanonicalizer $jcs): stdClass
    {
        if (isset($tool->contract_hash)) {
            $source = clone $tool;
            unset($source->contract_hash);
            $digest = hash('sha256', self::canonical($source, $jcs));
            if (!in_array($tool->contract_hash, ['sha-256:'.$digest, 'jcs-sha256-v1:'.$digest], true)) {
                throw new RuntimeException('Invalid source contract hash for '.$tool->name);
            }
        }
        $capabilities = $tool->required_permissions ?? (isset($tool->required_capability) ? [$tool->required_capability] : []);
        if (!is_array($capabilities) || !array_is_list($capabilities) || count($capabilities) > 1) {
            throw new RuntimeException('Descriptor cannot express all capabilities for '.$tool->name);
        }
        $isDestructive = ($tool->destructive ?? ($tool->annotations->destructiveHint ?? false)) === true;
        $isReadOnly = $tool->read_only ?? ($tool->annotations->readOnlyHint ?? null);
        $risk = $rules->risk_overrides->{$tool->name} ?? $tool->risk_class ?? match ($tool->risk_mode ?? null) {
            'read' => 'read',
            'mutate_auto', 'mutate_hitl' => $isDestructive ? 'mutate_irreversible' : 'mutate_reversible',
            default => match ($isReadOnly) {
                true => 'read',
                false => ($isDestructive ? 'mutate_irreversible' : 'mutate_reversible'),
                default => null,
            },
        };
        $confirmed = $tool->requires_confirmation ?? (($tool->confirmation_policy->mode ?? 'none') === 'required');
        $feature = $tool->tariff_feature ?? $tool->tariff_slot ?? $tool->required_tariff_feature ?? $tool->required_tariff_slot ?? null;
        $resolvedFeature = $feature === null ? null : ($rules->legacy_features->{$feature} ?? $feature);
        if (is_string($resolvedFeature) && str_contains($resolvedFeature, ':')) {
            $resolvedFeature = null;
        }
        $wire = $tool->wire_name ?? str_replace('.', '_', $tool->name);
        $legacy = property_exists($tool, 'required_permissions') && property_exists($tool, 'read_only');
        $isV2 = ($tool->schema_version ?? 1) === 2;
        $confirmationTtl = $tool->confirmation_ttl_seconds
            ?? ($tool->confirmation_policy->ttl_seconds ?? ($legacy && $confirmed ? 300 : null));
        $idempotencyRequired = $tool->idempotency_required
            ?? ($isV2 ? $confirmed : ($legacy && $confirmed && ($tool->idempotent ?? false) === true));
        $descriptor = (object) [
            'name' => $tool->name,
            'wire_name' => $wire,
            'description' => $tool->description,
            'risk_class' => $risk,
            'requires_confirmation' => $confirmed,
            'tariff_feature' => $resolvedFeature,
            'required_capability' => $capabilities[0] ?? null,
            'confirmation_ttl_seconds' => $confirmationTtl,
            'idempotency_required' => $idempotencyRequired,
            'pinned' => in_array($tool->name, $rules->meta_tools, true) || in_array($wire, $pinned, true),
            'input_schema' => $tool->input_schema,
        ];
        foreach (['title', 'protocol_versions', 'cache_scope', 'mrtr_result_types', 'pii_redaction_mode', 'annotations', 'output_schema', 'x-flexcrm-logical-tool'] as $key) {
            if (property_exists($tool, $key)) {
                $descriptor->{$key} = $tool->{$key};
            }
        }
        $descriptor->contract_hash = 'sha-256:'.hash('sha256', self::canonical($descriptor, $jcs));

        return json_decode(self::canonical($descriptor, $jcs), flags: JSON_THROW_ON_ERROR);
    }

    /** @param list<stdClass> $tools */
    public static function encode(array $tools): string
    {
        return json_encode(['schema_version' => 1, 'tools' => $tools],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private static function readJson(string $path, ?JcsCanonicalizer $jcs = null): mixed
    {
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false) {
            throw new RuntimeException('Missing contract '.$path);
        }

        return json_decode($jcs === null ? $bytes : $jcs->canonicalize($bytes, zeroFloat: true), flags: JSON_THROW_ON_ERROR);
    }

    private static function canonical(mixed $value, JcsCanonicalizer $jcs): string
    {
        return $jcs->canonicalize(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true);
    }

    public static function assertFrozenAiContracts(string $root, JcsCanonicalizer $jcs): void
    {
        $manifest = self::readJson($root.'/apps/ai/service.json', $jcs);
        foreach (['contracts/ai/openapi.yaml', 'contracts/ai/wire.json', 'contracts/ai/asyncapi.yaml'] as $path) {
            $expected = $manifest->frozen_contract_sha256->{$path} ?? null;
            if (!is_string($expected) || !is_file($root.'/'.$path) || hash_file('sha256', $root.'/'.$path) !== $expected) {
                throw new RuntimeException('Frozen AI contract drift at '.$path);
            }
        }
        $wire = self::readJson($root.'/contracts/ai/wire.json', $jcs);
        $knowKit = self::readJson($root.'/contracts/ai/wire-knowkit.json', $jcs);
        $proxyma = self::readJson($root.'/contracts/ai/wire-proxyma-webhook.json', $jcs);
        // The combined contract scopes the webhook to its operation, leaving KnowKit unaffected.
        foreach ($proxyma->{'x-operations'} as $operation) {
            $operation->issuerCell = $proxyma->{'x-issuer-cell'};
            $operation->{'x-scope-claims'} = $proxyma->{'x-scope-claims'};
        }
        $operations = (object) [...(array) $knowKit->{'x-operations'}, ...(array) $proxyma->{'x-operations'}];
        if (self::canonical($wire->{'x-operations'}, $jcs) !== self::canonical($operations, $jcs)
            || self::canonical($wire->{'$defs'}, $jcs) !== self::canonical($proxyma->{'$defs'}, $jcs)
            || $wire->{'x-webhook-required-headers'} !== $proxyma->{'x-required-headers'}) {
            throw new RuntimeException('Frozen AI Wire contract drift.');
        }
    }

    /** @param list<stdClass> $tools @param array<string, list<string>> $cohorts */
    public static function lint(string $root, array $tools, array $cohorts, stdClass $rules, CanonicalJson $jcs): array
    {
        $schema = self::readJson($root.'/contracts/_shared/mcp-tool-descriptor.legacy.schema.json');
        $validator = new Validator();
        $hostValidator = new ToolSchemaValidator();
        $registry = new CanonicalToolRegistry($hostValidator, $jcs);
        $violations = [];
        $namespaces = [];
        $canonicalizer = new JcsCanonicalizer();
        foreach ($tools as $tool) {
            $name = $tool->name ?? '';
            $namespace = str_starts_with($name, 'smart_process_') ? 'sp'
                : (str_contains($name, '.') ? explode('.', $name, 2)[0] : explode('_', $name, 2)[0]);
            $namespaces[$namespace] = true;
            if (in_array($namespace, $rules->blocked_namespaces, true) || self::blocked($name, $rules)
                || preg_match('/\bai\.\*/', $tool->required_capability ?? '') === 1
                || self::blocked($tool->required_capability ?? '', $rules)
                || ($namespace === 'entitlements' && $tool->risk_class !== 'read')
                || ($namespace === 'identity' && $tool->risk_class !== 'read')) {
                $violations[] = ['name' => $name, 'code' => 'blocklisted_tool'];
            }
            try {
                if (($tool->input_schema ?? null) instanceof stdClass) {
                    $hostValidator->lint($tool->input_schema);
                }
                $source = clone $tool;
                unset($source->contract_hash);
                $digest = 'sha-256:'.hash('sha256', self::canonical($source, $canonicalizer));
                if (($tool->contract_hash ?? null) !== $digest) {
                    $violations[] = ['name' => $name, 'code' => 'invalid_published_contract_hash'];
                }
                // The registry accepts capability-free legacy surfaces as an empty permission list.
                if (($source->required_capability ?? null) === null) {
                    $source->required_permissions = [];
                }
                $registry->register($source);
            } catch (McpFailure $failure) {
                $violations[] = ['name' => $name, 'code' => $failure->getMessage()];
            } catch (Throwable) {
                $violations[] = ['name' => $name, 'code' => 'invalid_tool_descriptor'];
            }
            if (!$validator->validate($tool, $schema)->isValid()) {
                $violations[] = ['name' => $name, 'code' => 'descriptor_schema_violation'];
            }
            if (($tool->requires_confirmation && $tool->confirmation_ttl_seconds < $rules->minimum_confirmation_ttl_seconds)
                || (!$tool->requires_confirmation && $tool->confirmation_ttl_seconds !== null)
                || ($tool->pinned !== in_array($name, $rules->meta_tools, true) && $tool->risk_class !== 'read')
                || ($name === 'sales_move_deal_stage' && ($tool->required_capability !== 'sales.deal.move_stage' || $tool->pinned))) {
                $violations[] = ['name' => $name, 'code' => 'invalid_security_metadata'];
            }
            if (preg_match('/[\x{061C}\x{2066}-\x{2069}]/u', $tool->description) !== 0) {
                $violations[] = ['name' => $name, 'code' => 'invalid_tool_description'];
            }
        }
        foreach (array_diff($rules->required_namespaces, array_keys($namespaces)) as $namespace) {
            $violations[] = ['name' => $namespace, 'code' => 'missing_namespace'];
        }
        if (count($tools) < $rules->minimum_tools) {
            $violations[] = ['name' => null, 'code' => 'insufficient_catalog_size'];
        }
        $registered = $registry->tools();
        $pinned = array_column(array_filter($tools, static fn (stdClass $tool): bool => $tool->pinned), 'wire_name');
        $cacheStable = self::promptCacheStable($registered, $cohorts, $rules, $pinned);
        if (!$cacheStable) {
            $violations[] = ['name' => null, 'code' => 'prompt_cache_unstable'];
        }
        $codes = array_count_values(array_column($violations, 'code'));

        return [
            'tools_count' => count($tools),
            'errors' => count($violations),
            'naming_violations' => ($codes['invalid_canonical_tool_name'] ?? 0) + ($codes['invalid_wire_tool_name'] ?? 0),
            'boundary_violations' => $codes['boundary_parameter_forbidden'] ?? 0,
            'float_violations' => $codes['non_integer_number'] ?? 0,
            'blocklist_violations' => $codes['blocklisted_tool'] ?? 0,
            'prompt_cache_stable' => $cacheStable,
            'violations' => $violations,
        ];
    }

    private static function blocked(string $value, stdClass $rules): bool
    {
        foreach ($rules->blocked_operation_patterns as $pattern) {
            if (preg_match('~'.$pattern.'~i', $value) !== 0) {
                return true;
            }
        }

        return false;
    }

    private static function promptCacheStable(array $tools, array $cohorts, stdClass $rules, array $pinned): bool
    {
        if ($cohorts === [] || !isset($cohorts['default'])) {
            return false;
        }
        $compiler = new PromptCacheCompiler($cohorts);
        $meta = array_map(static fn (string $name): string => str_replace('.', '_', $name), $rules->meta_tools);
        $cohortPins = array_unique(array_merge($meta, ...array_values($cohorts)));
        if (array_diff($pinned, $cohortPins) !== []) {
            return false;
        }
        foreach ($cohorts as $role => $reads) {
            $expected = [...$meta, ...$reads];
            sort($expected, SORT_STRING);
            $actual = array_keys($compiler->pinned($tools, $role));
            if (count($reads) !== $rules->role_core_reads || $actual !== $expected || array_diff($actual, $pinned) !== []) {
                return false;
            }
            $deferred = array_values(array_diff_key($tools, array_flip($actual)));
            if (count($deferred) < 10) {
                return false;
            }
            $definitions = $compiler->definitions($tools, $role, true);
            $system = [['type' => 'text', 'text' => 'Use the tools authorized for this session.']];
            $messages = [];
            $previousPrefix = null;
            for ($turn = 0; $turn < 10; ++$turn) {
                $hydrated = $compiler->appendHydration($messages, $deferred[$turn], 'm1-turn-'.$turn);
                if (array_slice($hydrated, 0, -1) !== $messages || count($hydrated) !== $turn + 1) {
                    return false;
                }
                $request = $compiler->withCacheBreakpoints($definitions, $system, $hydrated, 0);
                $lastPinned = count($expected) - 1;
                if (($request['tools'][$lastPinned]['cache_control']['ttl'] ?? null) !== '1h'
                    || ($request['system'][0]['cache_control']['ttl'] ?? null) !== '1h'
                    || ($request['messages'][0]['content'][0]['cache_control']['ttl'] ?? null) !== '5m'
                    || ($hydrated[$turn]['content'][0]['tool_use_id'] ?? null) !== 'm1-turn-'.$turn
                    || ($hydrated[$turn]['content'][0]['content'] ?? null) !== json_encode(
                        $deferred[$turn]->definition(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                    )) {
                    return false;
                }
                foreach ($request['tools'] as $tool) {
                    if (($tool['defer_loading'] ?? false) === true && array_key_exists('cache_control', $tool)) {
                        return false;
                    }
                }
                $prefix = json_encode([$request['tools'], $request['system']], JSON_THROW_ON_ERROR);
                // The simulated cache treats each UTF-8 byte as a token and hits only on an identical prefix.
                $cacheReadInputTokens = $previousPrefix === $prefix ? strlen($prefix) : 0;
                if ($turn > 0 && $cacheReadInputTokens === 0) {
                    return false;
                }
                $previousPrefix = $prefix;
                $messages = $hydrated;
            }
        }

        return true;
    }

    private function lintCatalog(string $root, array $tools, array $cohorts, stdClass $rules, CanonicalJson $jcs): int
    {
        $receipt = self::lint($root, $tools, $cohorts, $rules, $jcs);
        $path = $this->option('catalog');
        if (!is_string($path) || !is_file($path) || file_get_contents($path) !== self::encode($tools)) {
            ++$receipt['errors'];
            $receipt['violations'][] = ['name' => null, 'code' => 'frozen_catalog_drift'];
        }
        $this->line(json_encode($receipt, JSON_THROW_ON_ERROR | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));

        return $receipt['errors'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function writeAtomically(string $path, string $bytes): void
    {
        $temporary = tempnam(dirname($path), '.mcp-catalog-');
        if ($temporary === false) {
            throw new RuntimeException('Could not stage the frozen MCP catalog.');
        }
        try {
            if (file_put_contents($temporary, $bytes) !== strlen($bytes) || !chmod($temporary, 0644) || !rename($temporary, $path)) {
                throw new RuntimeException('Could not publish the frozen MCP catalog.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
