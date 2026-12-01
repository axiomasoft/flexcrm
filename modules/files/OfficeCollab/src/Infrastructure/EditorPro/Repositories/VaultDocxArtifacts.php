<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CommitScannedBlobAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\ScanStagedUploadAction;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\VaultBlob;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterBlob;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxLimits;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\DocxArtifactUpload;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;

final readonly class VaultDocxArtifacts implements DocxArtifactStore
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private ConnectionHygiene $hygiene,
        private ScanStagedUploadAction $scan,
        private CommitScannedBlobAction $commit,
        private BlobReader $reader,
    ) {}

    public function store(ScopeContext $scope, string $drive, string $operation, string $bytes, string $mime): string
    {
        $this->hygiene->assertIdle();
        if ($bytes === '' || strlen($bytes) > DocxLimits::BYTES) {
            throw new RuntimeException('DOCX artifact exceeds the byte limit.');
        }
        $vault = new FilesScope($scope);
        $staged = new DocxArtifactUpload($bytes, $mime);
        try {
            $this->scan->execute($staged, $operation, $vault->companyId(), $drive, new DateTimeImmutable('+60 seconds'));
            $this->commit->execute($vault, $staged, hrtime(true) + 60_000_000_000);

            return $this->describe($scope, 'sha256', $staged->sha256())->id;
        } finally {
            $staged->discard();
        }
    }

    public function read(ScopeContext $scope, string $blob): string
    {
        $this->hygiene->assertIdle();
        $handle = $this->describe($scope, 'id', $blob);
        if ($handle->size < 1 || $handle->size > DocxLimits::BYTES) {
            throw new RuntimeException('DOCX artifact exceeds the byte limit.');
        }

        $stream = $this->reader->open($handle);
        try {
            $bytes = stream_get_contents($stream, $handle->size + 1);
            if ($bytes === false || strlen($bytes) !== $handle->size || !hash_equals($handle->sha256, hash('sha256', $bytes))) {
                throw new RuntimeException('DOCX artifact failed its integrity check.');
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    private function describe(ScopeContext $scope, string $column, string $identity): VaultBlob
    {
        return $this->transaction->run($this->database->connection('pgsql'), $scope, static function () use ($scope, $column, $identity): VaultBlob {
            $row = Blob::query()->useWritePdo()->where('tenant_id', $scope->scopeId)->where($column, $identity)
                ->where('scope_key', 'tenant:'.$scope->scopeId)->where('disk', 'vaulter_s3')
                ->where('status', BlobStatus::Committed->value)->first();
            if (!$row instanceof Blob || !$row->isIntact() || $row->wrapped_dek === null || $row->storage_version === null) {
                throw new RuntimeException('DOCX artifact is unavailable.');
            }

            return VaulterBlob::describe($row);
        });
    }
}
