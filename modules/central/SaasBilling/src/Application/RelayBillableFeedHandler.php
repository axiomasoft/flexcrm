<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application;

use Brick\Math\BigInteger;
use FlexCrm\Modules\SaasBilling\Contracts\UsageRelayPort;
use LogicException;

final readonly class RelayBillableFeedHandler
{
    public function __construct(private UsageRelayPort $relay) {}

    public function handle(string $spaceId, string $windowId): bool
    {
        $this->relay->assertIdle();
        $window = $this->relay->window($spaceId, $windowId);
        if ($this->relay->completed($window)) {
            return true;
        }
        $position = $this->relay->position($window);
        while (($page = $this->relay->poll($window, $position)) !== []) {
            foreach ($page as $entry) {
                if ((string) BigInteger::of($position)->plus(1) !== $entry['sequence']) {
                    throw new LogicException('The Tariffler feed has a producer sequence gap.');
                }
                // The immutable source line is the durable intent. The Billium receipt must commit first.
                $receipt = $this->relay->ingest($window, $entry['line']);
                $this->relay->acknowledge($window, $entry['line'], $receipt);
                $position = $entry['sequence'];
            }
        }

        $closure = $this->relay->closure($window);
        if ($closure === null) {
            return false;
        }

        $closureReceipt = $this->relay->observe($window, $closure, $position);
        $this->relay->checkpoint($window, $closureReceipt);

        return $closureReceipt['watermark'] === $position;
    }
}
