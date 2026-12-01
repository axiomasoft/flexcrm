<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Contracts;

use DateTimeImmutable;

interface AuditArchiveStorage
{
    /** @param resource $archive */
    public function store(string $key, $archive, string $sha256, DateTimeImmutable $lockUntil): string;

    public function verify(string $uri, string $sha256, DateTimeImmutable $lockUntil): void;
}
