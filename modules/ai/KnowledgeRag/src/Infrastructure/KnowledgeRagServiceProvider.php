<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\KnowledgeRag\Application\{BatchAcl, Candidates, Snippets};
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\PostgresCandidates;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Ingestion\ConsumeRagEvents;
use FlexCrm\Modules\KnowledgeRag\Presentation\{RagOperationInvoker, RagWireController, VerifyHnswCommand};
use FlexCrm\Modules\McpHub\Contracts\OperationInvoker;
use FlexCrm\Modules\McpHub\Infrastructure\Repositories\PublishedToolCatalog;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class KnowledgeRagServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BatchAcl::class, FlexCrmBatchAclFilter::class);
        $this->app->bind(Candidates::class, PostgresCandidates::class);
        $this->app->bind(Snippets::class, PrivateSnippets::class);
        $contributor = PublishedToolCatalog::class.'.knowledge_rag';
        $this->app->bind($contributor, static fn (Application $app) => new PublishedToolCatalog(
            $app->basePath('../../contracts/ai/mcp-tools.json'), $app->make(JcsCanonicalizer::class),
        ));
        $this->app->tag($contributor, 'knowkit.mcp.tools');
        $this->app->extend(OperationInvoker::class, static fn (OperationInvoker $base, Application $app) =>
            $app->makeWith(RagOperationInvoker::class, ['fallback' => $base]));

        $this->callAfterResolving(QueueRegistry::class, static function (QueueRegistry $queue, Application $app): void {
            $queue->register(ConsumeRagEvents::JOB, static fn (array $payload): array => $app->make(ConsumeRagEvents::class)($payload));
        });
    }

    public function boot(Router $router): void
    {
        $this->assertHostManagedMigrations();
        $this->app['config']->set('database.connections.flexcrm_catalogs_ro', config('knowkit.catalog_connection'));
        $this->registerRoutes($router);
        if ($this->app->runningInConsole()) {
            $this->commands([VerifyHnswCommand::class]);
        }
    }

    private function assertHostManagedMigrations(): void
    {
        if (config('packman.schema.auto_load_migrations') !== false || config('knowkit.migrations.publish') !== false) {
            throw new \LogicException('KnowKit requires host-managed migrations.');
        }
    }

    private function registerRoutes(Router $router): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (RagWireController::ROUTES as $path => $name) {
            $router->post($path, RagWireController::class)->name($name);
        }
    }
}
