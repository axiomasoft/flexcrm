<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval;

use DateTimeImmutable;

interface AbsenceLookup
{
    public function available(): bool;

    /** @return array{id: string, deputy_id: ?string}|null */
    public function active(string $company, string $user, DateTimeImmutable $at): ?array;
}
