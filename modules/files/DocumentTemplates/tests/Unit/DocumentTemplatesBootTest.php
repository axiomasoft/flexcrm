<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\DocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\DualTrackDocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\RenderQueue;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;

final class DocumentTemplatesBootTest extends TestCase
{
    public function testFilesBootstrapRegistersProviderAndProtectedEntryPoints(): void
    {
        $root = dirname(__DIR__, 5);
        $providers = require $root.'/apps/files/bootstrap/providers.php';
        self::assertContains(DocumentTemplatesServiceProvider::class, $providers);
        $app = new Application($root.'/apps/files');
        $config = new Repository();
        $config->set('queue.connections.database.retry_after', 180);
        $app->instance('config', $config);
        $provider = new DocumentTemplatesServiceProvider($app);
        $provider->register();
        self::assertTrue($app->bound(DocumentTemplateCatalog::class));
        self::assertGreaterThan(RenderQueue::LEASE, $config->get('queue.connections.database.retry_after'));
    }

    public function testProviderBootsCrudRenderQueueAndWireRoutes(): void
    {
        $root = dirname(__DIR__, 5);
        $app = new Application($root.'/apps/files');
        $config = new Repository();
        $config->set('queue.connections.database.retry_after', 300);
        $app->instance('config', $config);
        $app->instance('files', new Filesystem());
        $router = new Router(new Dispatcher($app), $app);
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);
        $hygiene = new ConnectionHygiene($database);
        $app->instance(ConnectionHygiene::class, $hygiene);
        $queue = new QueueRegistry(new FileSecrets('/nonexistent-files-test-mount'), $hygiene);
        $provider = new DocumentTemplatesServiceProvider($app);
        $provider->register();
        self::assertSame(300, $config->get('queue.connections.database.retry_after'));
        $provider->boot($router, $queue);
        $router->getRoutes()->refreshNameLookups();
        self::assertInstanceOf(DualTrackDocumentRenderer::class, $app->make(DocumentRenderer::class));
        foreach (['index', 'store', 'show', 'update', 'delete', 'render', 'status'] as $name) {
            $route = $router->getRoutes()->getByName('files.templates.'.$name);
            self::assertNotNull($route);
            self::assertContains(RequireFilesScope::class, $route->middleware());
        }
        $wire = $router->getRoutes()->getByName('files.templates.render_from_snapshot');
        self::assertNotNull($wire);
        self::assertSame('internal/v1/files/templates/render-from-snapshot', $wire->uri());
        self::assertSame(['POST'], $wire->methods());
    }
}
