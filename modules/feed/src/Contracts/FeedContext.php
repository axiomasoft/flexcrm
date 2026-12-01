<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Contracts;

interface FeedContext
{
    public function accountId(): string;

    public function companyId(): ?string;

    public function actorId(): string;

    public function isHoldingAll(): bool;
}
