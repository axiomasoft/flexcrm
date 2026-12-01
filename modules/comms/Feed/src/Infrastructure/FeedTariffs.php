<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Contracts\Container\Container;

final readonly class FeedTariffs implements FeedEntitlements
{
    public function __construct(private Container $container) {}

    public function requireFeature(FeedAccess $access, string $feature): void
    {
        if (!$this->gate()->hasFeature($access->scope->accountId, $feature)) {
            throw new FeedProblem(403, 'feed-feature-disabled');
        }
    }

    public function limit(FeedAccess $access, string $metric): ?string
    {
        return $this->gate()->limitFor($access->scope->accountId, $metric);
    }

    private function gate(): TariffGatePort
    {
        if (!$this->container->bound(TariffGatePort::class)) {
            throw new FeedProblem(503, 'feed-entitlements-unavailable');
        }

        return $this->container->make(TariffGatePort::class);
    }
}
