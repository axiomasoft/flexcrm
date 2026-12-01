<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use FlexCrm\Modules\AgentRuntime\Contracts\RunContext;

final readonly class RunState
{
    /** @param list<string> $trustedIntents */
    public function __construct(public RunContext $context, public Integrity $integrity, public array $trustedIntents) {}
}
