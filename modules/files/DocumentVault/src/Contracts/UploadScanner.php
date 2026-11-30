<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

use DateTimeImmutable;

interface UploadScanner
{
    public function inspect(StagedUpload $staged, string $upload, string $company, string $drive, DateTimeImmutable $deadline): UploadScanVerdict;
}
