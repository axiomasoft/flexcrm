<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Contracts;

use Closure;
use Illuminate\Database\ConnectionInterface;

interface AccessPipelinePort
{
    /**
     * Prepare at transaction level zero using the admitted identity.
     *
     * @param list<string> $fields Resource schema paths, including container paths where declared.
     * @param array<string, mixed>|null $input Raw mutation input. Null denotes a read.
     * @param array<string, mixed> $query Parsed query parameters.
     * @param array<string, mixed>|null $resource Server-resolved facts about a specific resource.
     * @param list<ResolvedFieldPolicy> $narrowing Verified companion policies, such as agent and resource ACL policies.
     */
    public function prepare(
        string $permission,
        array $fields,
        ?string $feature = null,
        ?array $input = null,
        array $query = [],
        ?array $resource = null,
        array $narrowing = [],
        bool $collection = false,
    ): PreparedAuthorization;

    /** @param Closure(ConnectionInterface): mixed $work */
    public function execute(PreparedAuthorization $authorization, Closure $work): mixed;
}
