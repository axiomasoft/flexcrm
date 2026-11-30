<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface TusSession
{
    public function driveId(): string;

    public function sizeBytes(): int;

    public function receivedBytes(): int;

    public function expectedSha256(): ?string;
}
