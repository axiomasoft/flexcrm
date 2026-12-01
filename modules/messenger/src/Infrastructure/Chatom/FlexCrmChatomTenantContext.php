<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Container\Container;
use Tenant\Contracts\Runtime\TenantRuntime;

final readonly class FlexCrmChatomTenantContext implements TenantContext
{
    public function __construct(private Container $app) {}

    public function current(): ?TenantKey
    {
        $access = $this->app->bound('request') ? $this->app->make('request')->attributes->get(MessengerAccess::class) : null;
        if ($access instanceof MessengerAccess) {
            return TenantKey::from($access->scope->accountId);
        }

        $context = $this->app->bound(TenantRuntime::class) ? $this->app->make(TenantRuntime::class)->current()->context : null;

        return $context?->binding === null ? null : TenantKey::from($context->identity->id);
    }
}
