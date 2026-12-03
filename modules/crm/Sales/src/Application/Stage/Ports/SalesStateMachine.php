<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Ports;

use Closure;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

interface SalesStateMachine
{
    /** @param Closure(): array<string, mixed> $write @return array<string, mixed> */
    public function fire(SalesEntity $entity, string $from, string $to, Closure $write): array;
}
