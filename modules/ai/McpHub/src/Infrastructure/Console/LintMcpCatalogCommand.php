<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Console;

use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubBindings;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

final class LintMcpCatalogCommand extends Command
{
    protected $signature = 'mcp:catalog:lint {--json}';
    protected $description = 'Validate the published McpHub tool catalog.';

    public function handle(Application $app, ToolSchemaValidator $validator, CanonicalJson $jcs): int
    {
        $registry = new CanonicalToolRegistry($validator, $jcs);
        $violations = $this->packageViolations($app);
        try {
            foreach (McpHubBindings::descriptors($app) as $descriptor) {
                try {
                    $registry->register($descriptor);
                } catch (McpFailure $failure) {
                    $violations[] = ['name' => $descriptor->name ?? null, 'code' => $failure->getMessage()];
                } catch (Throwable) {
                    $violations[] = ['name' => $descriptor->name ?? null, 'code' => 'invalid_tool_descriptor'];
                }
            }
        } catch (Throwable) {
            $violations[] = ['name' => null, 'code' => 'catalog_unavailable'];
        }
        if ($registry->tools() === []) {
            $violations[] = ['name' => null, 'code' => 'empty_catalog'];
        }
        $codes = array_count_values(array_column($violations, 'code'));
        $receipt = [
            'tools' => count($registry->tools()), 'errors' => count($violations),
            'boundary_violations' => $codes['boundary_parameter_forbidden'] ?? 0,
            'float_violations' => $codes['non_integer_number'] ?? 0,
            'violations' => $violations,
        ];
        $this->line(json_encode($receipt, JSON_THROW_ON_ERROR | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));

        return $violations === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<array{name: ?string, code: string}> */
    private function packageViolations(Application $app): array
    {
        try {
            $lock = json_decode($app->make('files')->get($app->basePath('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
            $packages = [...$lock['packages'], ...$lock['packages-dev']];
        } catch (Throwable) {
            return [['name' => null, 'code' => 'dependency_lock_unavailable']];
        }
        if ($packages === []) {
            return [['name' => null, 'code' => 'empty_dependency_lock']];
        }
        $violations = [];
        foreach ($packages as $package) {
            $name = $package['name'] ?? '';
            if (str_starts_with($name, 'axiomasoft/corex')) {
                $violations[] = ['name' => $name, 'code' => 'forbidden_dependency'];
            }
        }

        return $violations;
    }
}
