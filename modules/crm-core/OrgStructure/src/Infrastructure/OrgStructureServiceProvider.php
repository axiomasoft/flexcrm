<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure;

use Illuminate\Support\ServiceProvider;

final class OrgStructureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\OrgStructure\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });

        OrgStructureBindings::register($this->app);
    }
}
