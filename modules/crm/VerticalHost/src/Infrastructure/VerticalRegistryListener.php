<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCMS\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\VerticalHost\VerticalHostModule;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Foundation\Application;
use RuntimeException;

final readonly class VerticalRegistryListener
{
    public function __construct(
        private Application $app,
        private VerticalRegistryCompiler $compiler,
        private ManifestCompiler $sdkCompiler,
    ) {}

    public function handle(CommandFinished $event): void
    {
        if ($event->command !== 'modules:compile' || $event->exitCode !== 0) {
            return;
        }

        $cache = $this->app->basePath(config('packman.modules.cache_path', 'bootstrap/cache/modules.php'));
        $manifests = config('verticals.manifests', []);
        if ($manifests !== []) {
            $this->compiler->write($cache, $manifests, config('verticals.reserved', []));
        }

        $root = dirname($this->app->basePath(), 2);
        $registry = json_decode((string) file_get_contents($root.'/architecture/manifests/modules.json'), true, flags: JSON_THROW_ON_ERROR);
        $paths = [];
        foreach ($registry['modules'] as $module) {
            if ($module['cell'] === 'crm' && $module['kind'] === 'vertical') {
                $paths[] = $root.'/'.$module['path'].'/manifest/app-manifest.v2.json';
            }
        }
        foreach ((new VerticalHostModule())->federatedModules() as $class) {
            $paths[] = $this->app->make($class)->manifestPath();
        }
        $documents = array_map(static fn (string $path): string =>
            file_get_contents($path) ?: throw new RuntimeException('Cannot read app manifest '.$path), $paths);
        $schemaJson = file_get_contents($root.'/contracts/_shared/app-manifest.v2.schema.json')
            ?: throw new RuntimeException('Cannot read app-manifest.v2.schema.json');
        $_compiled = $this->sdkCompiler->compileVerticalManifests($documents, dirname($cache).'/verticals.php', $schemaJson);
    }
}
