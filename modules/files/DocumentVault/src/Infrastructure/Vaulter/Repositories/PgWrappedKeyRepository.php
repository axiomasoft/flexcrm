<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use Closure;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Contracts\WrappedKeyRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final readonly class PgWrappedKeyRepository implements WrappedKeyRepository
{
    public function __construct(private DatabaseManager $database, private OfficeFilesTransactionContext $transaction) {}

    public function rewrapBatch(VaultScope $scope, string $activeKeyId, Closure $rewrap): int
    {
        $context = FilesScope::context($scope);

        return $this->transaction->run($this->database->connection('pgsql'), $context, function (Connection $db) use ($context, $activeKeyId, $rewrap): int {
            $blobs = $db->table('files.v_blobs')->where('tenant_id', $context->scopeId);
            $rows = (clone $blobs)->where('encryption_key_id', '<>', $activeKeyId)
                ->where('wrapped_dek', 'like', 'files-v1:%')->where('status', 'committed')
                ->orderBy('id')->limit(500)->lock('FOR UPDATE SKIP LOCKED')
                ->get(['id', 'encryption_key_id', 'wrapped_dek']);
            foreach ($rows as $row) {
                (clone $blobs)->where('id', $row->id)->update([
                    'encryption_key_id' => $activeKeyId,
                    'wrapped_dek' => $rewrap((string) $row->encryption_key_id, $row->wrapped_dek),
                ]);
            }

            return $rows->count();
        });
    }
}
