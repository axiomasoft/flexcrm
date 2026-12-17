<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Ports;

use Closure;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use Tariffler\Core\Data\CommandIdentity;

interface TarifflerAuthority
{
    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function runRead(MeteringScope $scope, string $action, Closure $operation): mixed;

    /**
     * @template T
     * @param Closure(CommandIdentity): T $operation
     * @return T
     */
    public function runCommand(MeteringScope $scope, CommandIdentity $identity, Closure $operation): mixed;
}
