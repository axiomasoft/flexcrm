<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use SocKit\Actors\Contracts\TenantResolver;
use SocKit\Support\Data\InstallationRef;

final readonly class SocKitTenant implements TenantResolver
{
    public function __construct(private SocKitActor $actors) {}

    public function current(): InstallationRef
    {
        return $this->actors->current()->installation;
    }
}
