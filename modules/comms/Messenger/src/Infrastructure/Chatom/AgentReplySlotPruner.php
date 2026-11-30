<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Carbon\CarbonInterface;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use FlexCrm\Modules\Messenger\Application\Ports\AgentReplyRetention;

final readonly class AgentReplySlotPruner implements RetentionPruner
{
    private const int BATCH_SIZE = 1000;

    public function __construct(private AgentReplyRetention $retention) {}

    public function retentionDays(): int
    {
        return 30;
    }

    public function prune(SpaceDefinitions $spaces, CarbonInterface $cutoff): string
    {
        $changes = 0;
        $slots = 0;
        foreach ($spaces->all() as $space) {
            $id = $space->getId();
            $changes += $this->drain($this->retention->deleteChanges(...), $id, $cutoff);
            $slots += $this->drain($this->retention->deleteSlots(...), $id, $cutoff);
        }

        return "Pruned {$changes} committed reply change(s) and {$slots} committed reply slot(s).";
    }

    private function drain(callable $delete, string $space, CarbonInterface $cutoff): int
    {
        $total = 0;
        do {
            $count = $delete($space, $cutoff, self::BATCH_SIZE);
            $total += $count;
            if ($count === self::BATCH_SIZE) {
                usleep(100_000);
            }
        } while ($count === self::BATCH_SIZE);

        return $total;
    }
}
