<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

use Closure;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;

interface AccessCommandStorePort
{
    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function withinAuthorityTransaction(PreparedAuthorization $auth, Closure $work): mixed;

    public function touchPanel(PreparedAuthorization $auth): void;

    public function tryLockCommand(object $db, RoleMutationCommand $command): void;

    public function observeReplay(object $db, RoleMutationCommand $command): ?RoleMutationOutcome;

    public function rememberOutcome(object $db, RoleMutationCommand $command, RoleMutationOutcome $outcome): void;
}
