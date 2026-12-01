<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Foundation\Application;

final readonly class VerticalRegistryListener
{
    public function __construct(private Application $app, private VerticalRegistryCompiler $compiler) {}

    public function handle(CommandFinished $event): void
    {
        $manifests = config('verticals.manifests', []);
        if ($event->command === 'modules:compile' && $event->exitCode === 0 && $manifests !== []) {
            $this->compiler->write($this->app->bootstrapPath('cache/modules.php'), $manifests, config('verticals.reserved', []));
        }
    }
}
