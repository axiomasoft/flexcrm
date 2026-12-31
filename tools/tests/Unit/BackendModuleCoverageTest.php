<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class BackendModuleCoverageTest extends TestCase
{
    public function testOnlyRegisteredModulesOccupyModuleDirectoriesAndEveryModuleHasTests(): void
    {
        $root = dirname(__DIR__, 3);
        $manifest = json_decode(file_get_contents($root.'/architecture/manifests/modules.json'), true, flags: JSON_THROW_ON_ERROR);
        $modules = array_column($manifest['modules'], 'path');
        $profilesPath = $root.'/architecture/manifests/profiles.json';
        if (is_file($profilesPath)) {
            $profiles = json_decode((string) file_get_contents($profilesPath), true, flags: JSON_THROW_ON_ERROR);
            foreach ($profiles['profiles']['modular-box']['box_modules'] ?? [] as $boxModule) {
                if (is_array($boxModule) && is_string($boxModule['path'] ?? null)) {
                    $modules[] = $boxModule['path'];
                }
            }
        }
        $directories = array_map(static fn ($dir) => substr($dir, strlen($root) + 1), glob($root.'/modules/*/*', GLOB_ONLYDIR));
        sort($modules);
        sort($directories);
        self::assertNotEmpty($modules);
        self::assertSame($modules, $directories, 'Keep deployment and tooling directories outside modules/.');

        $config = simplexml_load_file($root.'/phpunit.xml');
        foreach ($modules as $module) {
            $unit = $module.'/tests/Unit';
            $tests = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$unit, \FilesystemIterator::SKIP_DOTS));
            self::assertNotEmpty(iterator_to_array(new \RegexIterator($tests, '/Test\.php$/')), $unit);
            $suites = $config->xpath("//testsuite[directory='$unit' or (directory='$module/tests' and not(exclude='$unit'))]");
            self::assertCount(1, $suites, $unit);
        }
    }
}
