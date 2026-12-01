<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Consumers;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Wire\Signing\WireContext;

interface VerifiedAclDeliveryContext
{
    public function scope(ConsumedDelivery $delivery): ScopeContext;

    public function crm(ConsumedDelivery $delivery): WireContext;
    public function roleSlug(ConsumedDelivery $delivery): ?string;
}
