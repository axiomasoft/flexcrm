<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Acl;

interface SubjectDirectory
{
    /** @return list<string>|null Null means the user, role or company is unavailable. */
    public function departments(string $company, string $user, string $activeRole): ?array;
}
