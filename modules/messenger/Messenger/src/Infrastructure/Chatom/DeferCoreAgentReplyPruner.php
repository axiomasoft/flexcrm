<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Carbon\CarbonInterface;
use Chatom\Agents\Contracts\AgentReplyPruner;
use Chatom\Agents\Data\AgentReplyPruneResult;

/** The registered host retention extension performs the committed-only pass. */
final class DeferCoreAgentReplyPruner implements AgentReplyPruner
{
    public function prune(CarbonInterface $cutoff, int $batchSize = 500): AgentReplyPruneResult
    {
        return new AgentReplyPruneResult(slots: 0, changes: 0);
    }
}
