<?php

declare(strict_types=1);

namespace FlexCrm\Box\Tests\Unit;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Bus\OperationRouteResolver;
use Flex\Runtime\Topology\CompiledTopology;
use FlexCrm\Box\BridgeSitesFlexCms\FlexCmsSiteAdapter;
use FlexCrm\Box\ControlPlane\BoxControlPlane;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class BoxBootstrapTest extends TestCase
{
    public function testBoxAppBootsWithModularBoxTopologyWithoutCentralOrTenantPostgres(): void
    {
        $boxPath = dirname(__DIR__, 2);
        self::assertFileExists($boxPath.'/bootstrap/app.php');
        self::assertFileExists($boxPath.'/composer.lock');

        $composer = json_decode((string) file_get_contents($boxPath.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('axiomasoft/tenant-postgres', $composer['conflict'] ?? []);
        self::assertArrayNotHasKey('axiomasoft/tenant-postgres', $composer['require'] ?? []);

        $providers = (string) file_get_contents($boxPath.'/bootstrap/providers.php');
        self::assertStringNotContainsString('modules/'.'central', $providers);
        self::assertStringNotContainsString('FlexCrm\\Modules\\Central', $providers);
        self::assertStringNotContainsString('Provisioning', $providers);

        $probe = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$config = $app->make(Illuminate\Contracts\Config\Repository::class);
$publisher = $app->make(FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort::class);
$cp = $app->make(FlexCrm\Box\ControlPlane\BoxControlPlane::class);
$routes = $app->make(Flex\Operations\Bus\OperationRouteResolver::class);
echo json_encode([
    'topology' => $config->get('runtime.topology'),
    'pm_max_requests' => $config->get('runtime.pm_max_requests'),
    'octane_allowed' => $config->get('runtime.octane_allowed'),
    'publisher' => $publisher::class,
    'control_plane' => $cp::class,
    'crm_route' => $routes->resolve('crm.leads.create'),
    'cms_route' => $routes->resolve('cms.publication.publish_release'),
    'unknown_route' => $routes->resolve('missing.module.operation'),
    'compiled_apps' => $app->make(Flex\Runtime\Topology\CompiledTopology::class)->appSlugs,
    'compiled_topology' => $app->make(Flex\Runtime\Topology\CompiledTopology::class)->topology->value,
], JSON_THROW_ON_ERROR);
PHP;

        $process = new Process([PHP_BINARY, '-r', $probe], $boxPath, [
            'APP_ENV' => 'testing',
            'APP_CONFIG_CACHE' => sys_get_temp_dir().'/flexcrm-box-boot-'.bin2hex(random_bytes(6)).'.php',
            'APP_PACKAGES_CACHE' => sys_get_temp_dir().'/flexcrm-box-pkg-'.bin2hex(random_bytes(6)).'.php',
            'APP_SERVICES_CACHE' => sys_get_temp_dir().'/flexcrm-box-svc-'.bin2hex(random_bytes(6)).'.php',
            'DB_USERNAME' => 'unit_sinkhole',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '1',
        ]);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());

        $payload = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(RuntimeTopology::ModularBox->value, $payload['topology']);
        self::assertSame(1, $payload['pm_max_requests']);
        self::assertFalse($payload['octane_allowed']);
        self::assertSame(FlexCmsSiteAdapter::class, $payload['publisher']);
        self::assertSame(BoxControlPlane::class, $payload['control_plane']);
        self::assertSame('local', $payload['crm_route']);
        self::assertSame('local', $payload['cms_route']);
        self::assertNull($payload['unknown_route']);
        self::assertSame(['box'], $payload['compiled_apps']);
        self::assertSame('modular-box', $payload['compiled_topology']);
    }
}
