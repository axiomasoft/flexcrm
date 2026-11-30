<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Upload\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Contracts\TusStaging;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;

final readonly class CompleteTusUploadAction
{
    public function __construct(
        private TusUploadRepository $uploads,
        private TusStaging $staging,
        private ScanStagedUploadAction $scan,
        private CommitScannedBlobAction $persist,
    ) {}

    /** @return array{node_id:string, revision_id:string} */
    public function execute(VaultScope $scope, object $actor, string $upload, string $idempotencyKey): array
    {
        if (preg_match('/\A[\x21-\x7e]{1,256}\z/', $idempotencyKey) !== 1) {
            throw new UploadRefusal('invalid_idempotency_key', 422);
        }
        $deadline = hrtime(true) + 300_000_000_000;
        $session = $this->uploads->prepare($scope, $actor, $upload, $idempotencyKey);
        if (is_array($session)) {
            return $session;
        }
        $prepared = $this->staging->open($session, $deadline);
        try {
            $expectedSha256 = $session->expectedSha256();
            if ($prepared->sizeBytes() !== $session->sizeBytes() || $prepared->sizeBytes() !== $session->receivedBytes()
                || ($expectedSha256 !== null && !hash_equals(strtolower($expectedSha256), $prepared->sha256()))) {
                throw new UploadRefusal('upload_content_mismatch', 422);
            }
            $remaining = intdiv($deadline - hrtime(true), 1_000_000_000);
            if ($remaining < 1) {
                throw new UploadRefusal('upload_deadline_exhausted', 503);
            }
            $this->scan->execute(
                $prepared,
                $upload,
                $scope->companyId(),
                $session->driveId(),
                (new DateTimeImmutable())->modify("+{$remaining} seconds"),
            );
            $this->persist->execute($scope, $prepared, $deadline);
            if (hrtime(true) >= $deadline) {
                throw new UploadRefusal('upload_deadline_exhausted', 503);
            }

            return $this->uploads->complete($scope, $actor, $upload, $idempotencyKey, $prepared);
        } finally {
            $prepared->discard();
        }
    }
}
