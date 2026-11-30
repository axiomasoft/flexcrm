<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Contracts;

use Closure;

interface AuthorityWriteRootPort
{
    /**
     * @template T
     * @param Closure(object): T $mutation SQL-only mutation, including any authority changes made through AzGuard.
     * @param non-empty-list<array{principal_type: string, principal_id: string, company_id: string}> $affected
     * @return T
     */
    public function run(PreparedAuthorization $authorization, Closure $mutation, array $affected, object $event): mixed;
}
