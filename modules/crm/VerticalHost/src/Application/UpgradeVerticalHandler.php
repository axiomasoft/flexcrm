<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Contracts\VerticalSlotReader;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase as Phase;
use FlexCrm\Modules\VerticalHost\Domain\ZeroRuntimeDdlGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalLifecycleStore;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalRegistry;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;

final readonly class UpgradeVerticalHandler
{
    public function __construct(
        private VerticalRegistry $registry,
        private VerticalSlotReader $slots,
        private VerticalLifecycleStore $store,
        private ModuleLifecycle $lifecycle,
    ) {}

    public function __invoke(VerticalDescriptor $descriptor, AccessProofContract $proof): void
    {
        if ($this->slots->verticalSlotState($proof->accountId(), $descriptor->slot, true, $proof->policyEpoch()) !== 'active') {
            throw new WireError('tariff_slot_disabled', 403, 'The vertical slot is inactive.');
        }
        $vertical = $this->registry->resolve($descriptor);
        ZeroRuntimeDdlGuard::assertDrafts($vertical->processTemplateDrafts());
        $module = $vertical->moduleManifest()->composerName;
        $this->store->run(function () use ($module): void {
            $this->store->lock($module);
            if ($this->store->phase($module) !== Phase::Enabled) {
                throw new WireError('vertical_state_conflict', 409, 'Only enabled verticals can be upgraded.');
            }
            $this->store->setPhase($module, Phase::Upgrading);
            $this->lifecycle->upgrade($module);
            $this->store->assertLogicalClaims($module);
            $this->store->setPhase($module, Phase::Enabled);
        });
    }
}
