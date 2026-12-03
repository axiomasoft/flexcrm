<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

interface VerticalSlotReader
{
    /** Return the verified slot state, or null if no applicable slot exists. */
    public function verticalSlotState(string $account, string $slot, bool $write, int $minimumEpoch): ?string;
}
