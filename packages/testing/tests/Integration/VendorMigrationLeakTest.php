<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class VendorMigrationLeakTest extends TestCase
{
    public function testNoVendorOrPrivateMigrationPathsInCell(): void
    {
        $cell = getenv('TEST_SERVICE_PATH');
        self::assertIsString($cell);
        /** @var Application $app */
        $app = require $cell.'/bootstrap/app.php';
        try {
            $app->make(Kernel::class)->bootstrap();
            self::assertFalse($app->make('config')->get('packman.schema.auto_load_migrations'));
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }

        $root = dirname($cell, 2);
        $inventory = json_decode((string) file_get_contents($cell.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $monitored = [$root.'/.private', $root.'/.private-vendor'];
        foreach ([...($inventory['packages'] ?? []), ...($inventory['packages-dev'] ?? [])] as $package) {
            if (preg_match('#\A(?:axiomasoft|knowkit|agentools)/#', $package['name']) !== 1) {
                continue;
            }
            $monitored[] = $cell.'/vendor/'.$package['name'];
            if (InstalledVersions::isInstalled($package['name'])) {
                $installed = InstalledVersions::getInstallPath($package['name']);
                if ($installed !== null) {
                    $monitored[] = $installed;
                }
            }
        }
        foreach ($app->make('migrator')->paths() as $path) {
            self::assertDoesNotMatchRegularExpression('#(?:^|/)(?:vendor/(?:axiomasoft|knowkit|agentools)|\.private(?:-vendor)?)(?:/|$)#', $path);
            foreach ($monitored as $directory) {
                $resolved = realpath($directory) ?: $directory;
                $candidate = realpath($path) ?: $path;
                self::assertFalse($candidate === $resolved || str_starts_with($candidate, $resolved.'/'), $path);
            }
        }
    }
}
