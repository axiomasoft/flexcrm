<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexCrm\Modules\Audit\Domain\AuditPartition;

interface AuditPartitions
{
    public function ensure(): void;

    /** @return list<AuditPartition> */
    public function attached(): array;

    public function state(AuditPartition $partition): string;

    public function detach(AuditPartition $partition): void;

    public function drop(AuditPartition $partition): void;
}
