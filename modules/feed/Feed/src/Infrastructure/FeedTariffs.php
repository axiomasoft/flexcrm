<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedReadAdmission;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Contracts\Container\Container;

final readonly class FeedTariffs implements FeedEntitlements
{
    public function __construct(private Container $container) {}

    public function requireFeature(FeedAccess $access, string $feature): void
    {
        $allowed = isset($access->scope->extensionGucs['feed.admission_permission'])
            ? $this->container->bound(FeedReadAdmission::class) && $this->container->make(FeedReadAdmission::class)->permits($access, $feature)
            : $this->gate()->hasFeature($access->scope->accountId, $feature);
        if (!$allowed) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.feature_disabled', 'Feed feature is disabled for this account.');
        }
    }

    public function limit(FeedAccess $access, string $metric): ?string
    {
        return $this->gate()->limitFor($access->scope->accountId, $metric);
    }

    private function gate(): TariffGatePort
    {
        if (!$this->container->bound(TariffGatePort::class)) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.entitlements_unavailable', 'Feed entitlements gate is unavailable.');
        }

        return $this->container->make(TariffGatePort::class);
    }
}
