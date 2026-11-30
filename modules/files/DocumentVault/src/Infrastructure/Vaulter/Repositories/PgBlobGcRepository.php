<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Contracts\BlobDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobGcRepository;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Domain\Custody\BlobRetention;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

final readonly class PgBlobGcRepository implements BlobGcRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private BlobRetention $retention,
    ) {}

    public function claim(VaultScope $scope, string $blobId, DateTimeImmutable $now): ?BlobDeletion
    {
        $context = FilesScope::context($scope);

        return $this->transaction->run($this->database->connection('pgsql'), $context, function (Connection $db) use ($context, $blobId, $now): ?BlobDeletion {
            $query = $this->candidate($db, $context, $blobId);
            $row = (clone $query)->whereIn('status', ['committed', 'tombstoned', 'deleting'])
                ->lock('FOR UPDATE SKIP LOCKED')->first();

            if ($row?->status === 'committed') {
                $cutoff = $now->setTimestamp($now->getTimestamp() + $this->retention->graceHours * 3600);
                $query->where('status', 'committed')->update(['status' => 'tombstoned', 'delete_after_at' => $cutoff]);

                return null;
            }
            if ($row === null || $row->delete_after_at === null || $row->storage_version === null || $row->storage_version === 'null'
                || $row->storage_version === $row->etag || str_starts_with($row->storage_version, 'etag:') || $row->storage_version === ''
                || !$this->retention->permitsDelete($now, new DateTimeImmutable($row->delete_after_at), new DateTimeImmutable($row->first_seen_at))) {
                return null;
            }
            if ($row->status === 'tombstoned' && $query->where('status', 'tombstoned')->update(['status' => 'deleting']) !== 1) {
                return null;
            }

            return new BlobDeletion($row->id, $row->storage_key, $row->disk, $row->storage_version);
        });
    }

    public function finish(VaultScope $scope, BlobDeletion $blob): bool
    {
        $context = FilesScope::context($scope);

        return $this->transaction->run($this->database->connection('pgsql'), $context, fn (Connection $db): bool =>
            $this->candidate($db, $context, $blob->id)->where('status', 'deleting')->where('storage_key', $blob->objectKey)
                ->where('storage_version', $blob->version)->delete() === 1,
        );
    }

    private function candidate(Connection $db, ScopeContext $scope, string $id): Builder
    {
        $query = $db->table('files.v_blobs')->where('tenant_id', $scope->scopeId)->where('id', $id)
            ->where('disk', 'vaulter_s3')->where('ref_count', 0)
            ->whereNotExists(static fn (Builder $pins) => $pins->from('files.v_blob_references')
                ->whereColumn('v_blob_references.blob_id', 'v_blobs.id'))
            ->whereNotExists(static fn (Builder $links) => $links->from('files.v_file_revision_blobs')
                ->whereColumn('v_file_revision_blobs.blob_id', 'v_blobs.id'))
            ->whereNotExists(static fn (Builder $revisions) => $revisions->from('files.v_file_revisions')
                ->whereColumn('v_file_revisions.blob_id', 'v_blobs.id')->orWhereColumn('v_file_revisions.manifest_blob_id', 'v_blobs.id'));

        // Absence of the legal-hold ledger is an unverified custody state. Until holds are mapped
        // to durable blob pins, any unreleased hold in this tenant prevents physical deletion.
        if ($db->scalar("SELECT pg_catalog.to_regclass('files.doc_legal_holds') IS NOT NULL") !== true) {
            return $query->whereRaw('false');
        }

        return $query->whereNotExists(static fn (Builder $holds) => $holds->from('files.doc_legal_holds')
            ->where('company_id', $scope->scopeId)->whereNull('released_at'));
    }
}
