<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RecordSigningEvidenceAction;
use FlexCrm\Modules\DocumentTemplates\Application\Render\Actions\RunDocumentRenderAction;
use FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\DocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderArtifactStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderJobStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateSourceReader;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\DualTrackDocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\FilesDocumentTemplates;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\RenderQueue;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderJobs;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderLegalHoldRecorder;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\RenderLegalHoldRecorder;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgTemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\SignedRenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SigningEvidenceRepository;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter\RenderActorGuard;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter\VaultRenderArtifactStore;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter\VaultTemplateSourceReader;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire\WorkflowsSigningSafeAccessClient;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\ReadSigningEvidenceWireHandler;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\RecordSigningEvidenceWireHandler;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Presentation\Streaming\StreamVaultFileController;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class DocumentTemplatesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Keep the shared database queue's retry window longer than the render lease.
        $config = $this->app->make('config');
        $retryAfterKey = 'queue.connections.database.retry_after';
        $config->set($retryAfterKey, max((int) $config->get($retryAfterKey), RenderQueue::LEASE + 1));

        $this->app->bind(DocumentTemplateCatalog::class, FilesDocumentTemplates::class);
        $this->app->bind(TemplateCatalog::class, PgTemplateCatalog::class);
        $this->app->bind(TemplateActorGuard::class, RenderActorGuard::class);
        $this->app->bind(TemplateSourceReader::class, VaultTemplateSourceReader::class);
        $this->app->bind(RenderJobStore::class, PgRenderJobs::class);
        $this->app->bind(RenderLegalHoldRecorder::class, PgRenderLegalHoldRecorder::class);
        $this->app->bind(RenderArtifactStore::class, VaultRenderArtifactStore::class);
        $this->app->bind(DocumentRenderer::class, DualTrackDocumentRenderer::class);
        $this->app->bind(RenderEntitlements::class, SignedRenderEntitlements::class);
        $this->app->singleton(SigningEvidenceRepository::class);
        $this->app->singleton(RecordSigningEvidenceAction::class, static fn ($app): RecordSigningEvidenceAction => new RecordSigningEvidenceAction(
            $app->make(SigningEvidenceRepository::class),
        ));
        $this->app->singleton(RecordSigningEvidenceWireHandler::class);
        $this->app->singleton(ReadSigningEvidenceWireHandler::class);
        $this->app->when(SignedRenderEntitlements::class)->needs(FileSecrets::class)
            ->give(static fn () => new FileSecrets('/run/secrets/files/tariffler-ed25519'));
        $this->app->bind(StreamVaultFileController::class, static fn ($app): StreamVaultFileController => new StreamVaultFileController(
            $app->make(StreamGrant::class),
            $app->make(DownloadRepository::class),
            $app->make(BlobReader::class),
            $app->make(DatabaseManager::class),
            static fn (ScopeContext $scope, array $inspected): bool => $app->make(WorkflowsSigningSafeAccessClient::class)->checkDownload($scope, $inspected),
        ));
    }

    public function boot(Router $router, QueueRegistry $queue): void
    {
        $queue->register(RenderQueue::TYPE, fn (array $payload) =>
            RenderQueue::handle($this->app->make(RunDocumentRenderAction::class), $payload));
        if ($this->app instanceof Application && !$this->app->routesAreCached()) {
            DocumentTemplatesEndpointCatalog::register($router, $this->app);
        }
    }
}
