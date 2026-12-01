<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Render;

interface RenderEntitlements
{
    /** Returns the exact byte limit, or null for a verified unlimited plan. */
    public function storageLimit(string $account, int $minimumEpoch = 1): ?string;
}
