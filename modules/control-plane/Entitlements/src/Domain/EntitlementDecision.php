<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain;

final readonly class EntitlementDecision
{
    public function __construct(public bool $allowed, public ?string $limit, public string $reason) {}
}
