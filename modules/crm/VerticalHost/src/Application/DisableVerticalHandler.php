<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase as Phase;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalLifecycleStore;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalRegistry;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Enums\Lifecycle\DisableReason;

final readonly class DisableVerticalHandler
{
    public function __construct(
        private VerticalRegistry $registry,
        private VerticalLifecycleStore $store,
        private ModuleLifecycle $lifecycle,
    ) {}

    public function __invoke(VerticalDescriptor $descriptor): void
    {
        $module = $this->registry->resolve($descriptor)->moduleManifest()->composerName;
        $this->store->run(function () use ($module): void {
            $this->store->lock($module);
            $phase = $this->store->phase($module);
            if ($phase === Phase::DisabledReadonly) {
                return;
            }
            if (!in_array($phase, [Phase::Enabled, Phase::SuspendedGrace], true)) {
                throw new WireError('vertical_state_conflict', 409, 'Cannot disable the vertical in its current state.');
            }
            // Packman's local disable hook freezes work and schedules any cross-cell effects after commit.
            $this->lifecycle->disable($module, DisableReason::Manual);
            $this->store->assertLogicalClaims($module);
            $this->store->setPhase($module, Phase::DisabledReadonly);
        });
    }
}
