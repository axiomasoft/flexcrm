<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use FlexCrm\Gate\Tests\BootAssertions;

require_once dirname(__DIR__, 4).'/tools/tests/Gate/CellAssertions.php';

final class BootTest extends TestCase
{
    use BootAssertions;

    private const CELL_PATH = __DIR__.'/../..';

    public function testColdBootResolvesTheAttendanceRepository(): void
    {
        $base = (string) realpath(self::CELL_PATH);
        $probe = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $repository = $app->make(FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository::class);
            echo $repository::class;
            PHP;
        $process = new Process([PHP_BINARY, '-r', $probe], $base, [
            'APP_CONFIG_CACHE' => sys_get_temp_dir().'/flexcrm-attendance-cold-'.bin2hex(random_bytes(6)).'.php',
        ]);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        self::assertSame(\FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg\PgTimesheetRepository::class, $process->getOutput());
    }

    public function testModulesCompilePublishesVerticalsForTheNextCrmProcess(): void
    {
        $base = (string) realpath(self::CELL_PATH);
        $relative = 'bootstrap/cache/verticals-test-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->ensureDirectoryExists($base.'/'.$relative);
        $probe = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, static function ($app) use ($argv): void {
                $app['config']->set('packman.modules.cache_path', $argv[1].'/modules.php');
            });
            if ($argv[2] === 'compile') {
                exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput(['artisan', 'modules:compile'])));
            }
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $registry = $app->make(FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry::class);
            $result = [];
            foreach ($registry->allManifests() as $slug => $manifest) {
                $module = $registry->resolveModule($slug);
                $class = $manifest['php_entrypoints']['module_class'] ?? null;
                $result[$slug] = [$module?->slug(), $class !== null && $app->providerIsLoaded($class)];
            }
            $legacy = $app->make(FlexCrm\Modules\VerticalHost\Infrastructure\VerticalRegistry::class);
            $descriptor = $legacy->get('construction');
            echo json_encode([$result, $legacy->resolve($descriptor)->moduleManifest()->composerName], JSON_THROW_ON_ERROR);
            PHP;
        try {
            $compile = new Process([PHP_BINARY, '-r', $probe, $relative, 'compile'], $base);
            $compile->run();
            self::assertTrue($compile->isSuccessful(), $compile->getOutput().$compile->getErrorOutput());
            self::assertFileExists($base.'/'.$relative.'/verticals.php');
            $read = new Process([PHP_BINARY, '-r', $probe, $relative, 'read'], $base);
            $read->run();
            self::assertTrue($read->isSuccessful(), $read->getOutput().$read->getErrorOutput());
            self::assertSame([
                ['aifina' => [null, false], 'construction' => ['construction', false], 'hospitality' => ['hospitality', false]],
                'flexcrm/construction',
            ], json_decode($read->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            $files->deleteDirectory($base.'/'.$relative);
        }
    }
}
