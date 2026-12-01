<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

use Closure;

interface RlsContextScopePort
{
    /** Execute and materialize a database read in a root, read-only scoped transaction. */
    public function read(
        string $installationRef,
        string $sellerRef,
        string $environment,
        ?string $intentOwnerNamespace,
        Closure $query,
    ): mixed;
}
