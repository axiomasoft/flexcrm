<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Stage\Ports;

use Closure;
use FlexCrm\Modules\Crm\Domain\Stage\SalesEntity;

interface SalesStateMachine
{
    /** @param Closure(): array<string, mixed> $write @return array<string, mixed> */
    public function fire(SalesEntity $entity, string $from, string $to, Closure $write): array;
}
