<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Problems\VerticalHostProblems;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalLifecycle;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase as Phase;
use FlexCrm\Modules\VerticalHost\Infrastructure\OfficeFilesHoldCheckAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalLifecycleStore;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalRegistry;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;

final readonly class PurgeVerticalHandler
{
    public function __construct(
        private VerticalRegistry $registry,
        private VerticalLifecycleStore $store,
        private ModuleLifecycle $lifecycle,
        private OfficeFilesHoldCheckAdapter $files,
    ) {}

    public function __invoke(VerticalDescriptor $descriptor, WireContext $context, string $operationId): void
    {
        $vertical = $this->registry->resolve($descriptor);
        if (!$vertical instanceof VerticalLifecycle) {
            throw new WireError('vertical_custody_unavailable', 503, 'Vertical custody is unavailable.');
        }
        $module = $vertical->moduleManifest()->composerName;
        $approved = fn (): bool => $vertical->approvedForPurge($context->accountId, $descriptor->slot, $operationId, $context->actorId);
        $batches = $this->store->run(function () use ($vertical, $module, $approved): ?array {
            $this->store->lock($module);
            $phase = $this->store->phase($module);
            if ($phase === Phase::Purged) {
                return null;
            }
            if ($phase !== Phase::DisabledReadonly) {
                throw new WireError('vertical_state_conflict', 409, 'Disable the vertical before requesting purge.');
            }
            if (!$approved()) {
                throw new WireError('vertical_purge_approval_required', 403, 'Purge requires dual-control approval.');
            }

            return [...$vertical->fileEntityBatches()];
        });
        if ($batches === null) {
            return;
        }
        foreach ($batches as $ids) {
            if ($this->files->hasLegalHold($context, $ids)) {
                throw VerticalHostProblems::purgeHoldActive('Files reported a legal hold.');
            }
        }

        $this->store->run(function () use ($vertical, $module, $batches, $approved): void {
            $this->store->lock($module);
            if ($this->store->phase($module) !== Phase::DisabledReadonly
                || [...$vertical->fileEntityBatches()] !== $batches || !$approved()) {
                throw new WireError('vertical_state_conflict', 409, 'Vertical purge prerequisites changed.');
            }
            $this->store->setPhase($module, Phase::Archiving);
            if ($vertical->hasLocalLegalHold()) {
                throw VerticalHostProblems::purgeHoldActive('The vertical reported a legal hold.');
            }
            $this->store->assertLogicalClaims($module);
            $vertical->deleteArchivedRows();
            $this->store->clearClaims($module);
            $this->lifecycle->uninstall($module, keepData: false);
            $this->store->setPhase($module, Phase::Purged);
        });
    }
}
