<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderReceiptDto;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderJobStore;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderAdmission;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter\RenderActor;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

final readonly class FilesDocumentTemplates implements DocumentTemplateCatalog
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private RenderEntitlements $entitlements,
        private RenderQueue $queue,
        private PgRenderAdmission $admission,
        private RenderJobStore $jobs,
    ) {}

    public function render(ScopeContext $scope, RenderRequestDto $request): RenderReceiptDto
    {
        RenderActor::forScope($scope);
        $limit = $this->entitlements->storageLimit($scope->accountId);
        $job = (string) Str::uuid7();
        $envelope = $this->queue->seal($scope, $job);

        return $this->transaction->run($this->database->connection('pgsql'), $scope,
            fn (Connection $db): RenderReceiptDto => $this->admission->append($db, $scope, $request, $job, $envelope, $limit));
    }

    public function status(ScopeContext $scope, string $job): RenderReceiptDto
    {
        RenderActor::forScope($scope);
        $this->entitlements->storageLimit($scope->accountId);

        return $this->jobs->status($scope, $job);
    }
}
