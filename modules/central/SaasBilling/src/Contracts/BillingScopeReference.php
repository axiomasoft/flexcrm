<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

interface BillingScopeReference
{
    public string $installationRef { get; }
    public string $sellerRef { get; }
    public string $environment { get; }
    public ?string $intentOwnerNamespace { get; }
}
