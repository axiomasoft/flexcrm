<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\ServiceProvider;
use ReflectionProperty;

final class TarifflerMigrationPrunerServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $prune = static function (Migrator $migrator): void {
            $ref = new ReflectionProperty($migrator, 'paths');
            $paths = array_values(array_filter(
                $migrator->paths(),
                static function (string $path): bool {
                    if (str_contains(str_replace('\\', '/', $path), '/tariffler/')) {
                        return false;
                    }
                    $resolved = realpath($path);

                    return $resolved === false || !str_contains(str_replace('\\', '/', $resolved), '/tariffler/');
                },
            ));
            $ref->setValue($migrator, $paths);
        };

        $this->app->booted(function () use ($prune): void {
            $this->callAfterResolving('migrator', $prune);
        });
    }
}
