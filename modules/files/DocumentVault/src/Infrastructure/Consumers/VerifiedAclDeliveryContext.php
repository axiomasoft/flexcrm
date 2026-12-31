<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Consumers;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Outbox\Contracts\ConsumedDelivery;
use FlexCMS\Wire\Signing\WireContext;

interface VerifiedAclDeliveryContext
{
    public function scope(ConsumedDelivery $delivery): ScopeContext;

    public function crm(ConsumedDelivery $delivery): WireContext;
    public function roleSlug(ConsumedDelivery $delivery): ?string;
}
