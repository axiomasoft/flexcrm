<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;

final readonly class VerticalPackmanContext implements ContextResolverInterface
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function current(): ?ContextScopeInterface
    {
        return $this->database->isActive() ? new ScopeRef($this->database->scope()->accountId) : null;
    }
}
