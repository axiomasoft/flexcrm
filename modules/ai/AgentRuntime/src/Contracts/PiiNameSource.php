<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

interface PiiNameSource
{
    /** @return iterable<string> Nominative names already filtered by the run's CRM and Org ACLs. */
    public function names(RunContext $run): iterable;
}
