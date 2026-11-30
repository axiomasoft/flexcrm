<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Upload\Actions;

use FlexCrm\Modules\DocumentVault\Contracts\TusPart;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartRepository;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartStorage;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;

final readonly class AppendTusPartAction
{
    public function __construct(private TusPartRepository $parts, private TusPartStorage $storage) {}

    /** @param resource $body */
    public function execute(VaultScope $scope, object $actor, string $upload, int $offset, mixed $body): int
    {
        $bytes = stream_get_contents($body, TusPart::MAX_BYTES + 1);
        if ($bytes === false || $bytes === '') {
            throw new UploadRefusal('invalid_upload_chunk', 422);
        }
        if (strlen($bytes) > TusPart::MAX_BYTES) {
            throw new UploadRefusal('upload_chunk_too_large', 413);
        }
        $part = $this->parts->reserve($scope, $actor, $upload, $offset, strlen($bytes), hash('sha256', $bytes));
        $this->storage->write($part, $bytes);

        return $this->parts->acknowledge($scope, $actor, $part);
    }
}
