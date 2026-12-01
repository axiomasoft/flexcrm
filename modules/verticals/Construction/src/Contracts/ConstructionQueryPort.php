<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Contracts;

interface ConstructionQueryPort
{
    public function objects(): array;

    public function workOrders(): array;

    public function acts(): array;
}
