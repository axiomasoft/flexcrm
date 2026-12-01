<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Ports;

use ControLLM\Contracts\Data\RateCardSnapshot;

interface RateCards
{
    /** @return array{id: string, snapshot: RateCardSnapshot} */
    public function active(string $provider, string $model): array;

    public function pinned(string $id, string $provider, string $model, string $digest): RateCardSnapshot;
}
