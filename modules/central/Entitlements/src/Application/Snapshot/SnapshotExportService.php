<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

use Closure;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Services\SnapshotLifecycleService;

final readonly class SnapshotExportService
{
    public function __construct(private SnapshotLifecycleService $lifecycle) {}

    public function read(string $space, string $account, int $minimumEpoch = 1): SignedSnapshot
    {
        return $this->lifecycle->read($space, $account, $minimumEpoch);
    }

    /**
     * @template T
     *
     * @param  (Closure(object, Closure(): SignedSnapshot): T)|null  $commit
     * @return ($commit is null ? SignedSnapshot : T)
     */
    public function export(
        AuthorityGrant $grant,
        ?object $deadline = null,
        ?Closure $commit = null,
        ?SnapshotWireIdentity $command = null,
    ): mixed {
        return $this->lifecycle->export($grant, $deadline, $commit, $command);
    }

    /**
     * @template T
     *
     * @param  Closure(object, Closure(): SignedSnapshot): T  $mutation
     * @return T
     */
    public function mutate(
        AuthorityGrant $grant,
        Closure $mutation,
        ?object $deadline = null,
        ?SnapshotWireIdentity $command = null,
    ): mixed {
        return $this->lifecycle->mutate($grant, $mutation, $deadline, $command);
    }
}
