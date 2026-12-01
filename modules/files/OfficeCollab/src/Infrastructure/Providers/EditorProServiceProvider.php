<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Providers;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxArchiveGuardPort;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxExchangePort;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewBridgeEvents;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewComments;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewPins;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewSuggestions;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\DocxQueue;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EditorProTables;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EmbeddedDocxCli;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\FilesReviewSchema;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\GuardDocxArchive;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\EditorProRoutes;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\RequireFilesReviewRoute;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\SettleReviewJournalCommands;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\ProcessSignedDocxJob;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories\PgDocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories\VaultDocxArtifacts;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories\VaulterReviewComments;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories\VaulterReviewPins;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories\VaulterReviewSuggestions;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Outbox\OutboxReviewBridgeEvents;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCommandController;
use Vaulter\EditorPro\Review\Schema\ReviewSchema;

final class EditorProServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $config = $this->app['config'];
        $config->set('vaulter.routes.middleware.authenticated', [
            ...$config->get('vaulter.routes.middleware.authenticated', []), RequireFilesReviewRoute::class,
        ]);
        $config->set('vaulter-documents.tiptap.block_ids', true);
        // The review pin protects pruning through Vaulter's RevisionPruneProtection SPI.
        $config->set('vaulter-editor-pro-review.pins.enforce_retention', false);
        // Keep Vaulter operation readiness aligned with the four review tables installed by Files.
        $this->app->extend(ReviewSchema::class, static fn (ReviewSchema $schema): FilesReviewSchema => new FilesReviewSchema($schema));
        $this->app->extend(HubCommandController::class, static fn (HubCommandController $controller, Application $app) =>
            new SettleReviewJournalCommands($controller, $app));
        $this->app->bind(DocxArchiveGuardPort::class, GuardDocxArchive::class);
        $this->app->bind(DocxArtifactStore::class, VaultDocxArtifacts::class);
        $this->app->bind(DocxExchangeJobs::class, PgDocxExchangeJobs::class);
        $this->app->bind(ReviewComments::class, VaulterReviewComments::class);
        $this->app->bind(ReviewSuggestions::class, VaulterReviewSuggestions::class);
        $this->app->bind(ReviewPins::class, VaulterReviewPins::class);
        $this->app->bind(ReviewBridgeEvents::class, OutboxReviewBridgeEvents::class);
        $this->app->bind(DocxExchangePort::class, static fn (Application $app): EmbeddedDocxCli => new EmbeddedDocxCli(
            $app->make(DocxArchiveGuardPort::class),
            $app->make(ConnectionHygiene::class),
            (string) $app['config']->get('vaulter-editor-pro.node_binary'),
            (string) $app['config']->get('vaulter-editor-pro.cli_path'),
            (string) $app['config']->get('vaulter-editor-pro.scratch_root'),
        ));
    }

    public function boot(TenantSqlGuard $guard, QueueRegistry $queue, Router $router): void
    {
        foreach (array_keys(EditorProTables::PARENTS) as $table) {
            $guard->register('pgsql', 'files', $table, 'tenant_id');
        }
        $queue->register(DocxQueue::TYPE, fn (array $payload) => $this->app->make(ProcessSignedDocxJob::class)->handle($payload));
        if (!$this->app->routesAreCached()) {
            EditorProRoutes::register($router);
        }
    }
}
