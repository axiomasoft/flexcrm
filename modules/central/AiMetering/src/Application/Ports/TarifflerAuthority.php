<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Ports;

use Closure;

interface TarifflerAuthority
{
    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function run(string $account, string $action, ?string $key, Closure $operation): mixed;
}
