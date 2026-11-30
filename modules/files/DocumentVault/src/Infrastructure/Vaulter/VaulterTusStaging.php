<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload as VaultStagedUpload;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartStorage;
use FlexCrm\Modules\DocumentVault\Contracts\TusSession;
use FlexCrm\Modules\DocumentVault\Contracts\TusStaging;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Uploads\PreparedUpload;
use Vaulter\Drive\Uploads\StagedUpload;
use Vaulter\Media\Cas\FlysystemStorageDriver;

final readonly class VaulterTusStaging implements TusStaging
{
    public function __construct(private StagedUpload $staging, private DatabaseManager $database, private TusPartStorage $parts) {}

    public function open(TusSession $session, int $deadline): VaultStagedUpload
    {
        if (!$session instanceof VaulterTusSession) {
            throw new LogicException('Vault TUS staging requires a Vaulter upload session.');
        }
        $row = $session->row;
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);
        if (!$row->relationLoaded('storage')) {
            throw new LogicException('The Vault upload staging disk must be determined during admission.');
        }

        $prepared = FlysystemStorageDriver::withinS3Budget(
            static fn (): float => max(0, $deadline - hrtime(true)) / 1_000_000_000,
            function () use ($row): PreparedUpload {
                $stream = $row->relationLoaded('filesUploadParts') ? $this->assemble($row) : $this->staging->readStream($row);
                if (!is_resource($stream)) {
                    throw new UploadRefusal('upload_session_incomplete', 422);
                }
                try {
                    $name = $row->target_name ?? 'upload.bin';

                    return $this->staging->stageSource(UploadSource::fromStream($stream, $name), 5_368_709_120, $row->mime_type);
                } finally {
                    fclose($stream);
                }
            },
        );

        return new VaulterStagedUpload($prepared);
    }
    /** @return resource */
    private function assemble(UploadSession $session): mixed
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new \RuntimeException('Vault upload could not allocate assembly storage.');
        }
        try {
            $offset = 0;
            foreach ($session->getRelation('filesUploadParts') as $part) {
                if ($part->offset !== $offset || fwrite($stream, $this->parts->read($part)) !== $part->size) {
                    throw new UploadRefusal('upload_content_mismatch', 422);
                }
                $offset = $part->endOffset();
            }
            if ($offset !== $session->total_size_bytes || !rewind($stream)) {
                throw new UploadRefusal('upload_content_mismatch', 422);
            }

            return $stream;
        } catch (\Throwable $failure) {
            fclose($stream);
            throw $failure;
        }
    }
}
