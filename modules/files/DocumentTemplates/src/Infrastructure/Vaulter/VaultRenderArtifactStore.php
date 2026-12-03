<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderArtifactStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderedArtifact;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\CommitRenderedRevision;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\VaultRenderDestinationRepository;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CommitScannedBlobAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\ScanStagedUploadAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterStagedUpload;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Vaulter\Drive\Actions\Files\IngestFileAction;
use Vaulter\Drive\Data\Files\IngestFileInput;

final readonly class VaultRenderArtifactStore implements RenderArtifactStore
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private ConnectionHygiene $hygiene,
        private VaultRenderDestinationRepository $destination,
        private IngestFileAction $ingest,
        private ScanStagedUploadAction $scan,
        private CommitScannedBlobAction $upload,
        private CommitRenderedRevision $commit,
    ) {}

    public function save(ScopeContext $scope, RenderClaim $claim, RenderedArtifact $artifact, ?string $limitBytes, int $deadline): void
    {
        $this->hygiene->assertIdle();
        $db = $this->database->connection('pgsql');
        [$context, $folder] = $this->transaction->run($db, $scope, function (Connection $db) use ($scope, $claim, $artifact, $limitBytes): array {
            $this->destination->assertFits($db, $scope->scopeId, $limitBytes, strlen($artifact->bytes));

            return $this->destination->authorize($scope, $claim->drive, $claim->folder, $claim->id);
        });
        $name = $claim->template->code.'-'.$claim->id.'.'.$artifact->extension;
        $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($stream === false) {
            throw DocumentTemplatesProblems::fromCode('render_staging_unavailable', 503);
        }
        try {
            if (fwrite($stream, $artifact->bytes) !== strlen($artifact->bytes) || !rewind($stream)) {
                throw DocumentTemplatesProblems::fromCode('render_staging_unavailable', 503);
            }
            $prepared = $this->ingest->prepare($context, new IngestFileInput(
                storage: $context->drive, stream: $stream, originalName: $name, mimeType: $artifact->mime, into: $folder,
                name: $name, declaredMimeType: $artifact->mime,
            ));
        } finally {
            fclose($stream);
        }
        $staged = new VaulterStagedUpload($prepared);
        try {
            $seconds = min(60, intdiv(max(0, $deadline - hrtime(true)), 1_000_000_000));
            if ($seconds < 1) {
                throw DocumentTemplatesProblems::fromCode('render_timeout', 503);
            }
            $this->scan->execute($staged, $claim->id, $scope->scopeId, $claim->drive, new DateTimeImmutable("+{$seconds} seconds"));
            $this->upload->execute(new FilesScope($scope), $staged, $deadline);
            if (hrtime(true) >= $deadline) {
                throw DocumentTemplatesProblems::fromCode('render_timeout', 503);
            }
            $preparedStream = $staged->readStream();
            if (!is_resource($preparedStream)) {
                throw DocumentTemplatesProblems::fromCode('render_staging_unavailable', 503);
            }
            try {
                $this->transaction->run($db, $scope, fn (Connection $db) =>
                    $this->commit->commit($db, $scope, $claim, $prepared, $preparedStream, $name, $limitBytes));
            } finally {
                fclose($preparedStream);
            }
        } finally {
            $staged->discard();
        }
    }
}
