<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Contracts;

use Closure;
use FlexChassis\Kernel\Events\EventEnvelope;
use Illuminate\Database\ConnectionInterface;

interface AuthorityWriteRootPort
{
    /**
     * @template T
     * @param Closure(ConnectionInterface): T $mutation SQL-only mutation, including any authority changes made through AzGuard.
     * @param non-empty-list<array{principal_type: string, principal_id: string, company_id: string}> $affected
     * @return T
     */
    public function run(PreparedAuthorization $authorization, Closure $mutation, array $affected, EventEnvelope $event): mixed;
}
