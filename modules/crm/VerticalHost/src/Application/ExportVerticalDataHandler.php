<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Contracts\AccessProofContract;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalExportPort;
use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase as Phase;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalLifecycleStore;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalRegistry;

final readonly class ExportVerticalDataHandler
{
    public function __construct(private VerticalRegistry $registry, private VerticalLifecycleStore $store) {}

    public function __invoke(VerticalDescriptor $descriptor, AccessProofContract $proof): string
    {
        $vertical = $this->registry->resolve($descriptor);
        if (!$vertical instanceof VerticalExportPort) {
            throw new WireError('vertical_export_unavailable', 503, 'Vertical export is unavailable.');
        }
        $module = $vertical->moduleManifest()->composerName;

        return $this->store->run(function () use ($vertical, $module, $proof): string {
            $this->store->lock($module);
            $phase = $this->store->phase($module);
            if (!in_array($phase, [Phase::Enabled, Phase::DisabledReadonly, Phase::SuspendedGrace], true)) {
                throw new WireError('vertical_export_unavailable', $phase === Phase::Purged ? 410 : 409, 'The vertical cannot be exported in its current state.');
            }

            return $vertical->requestExport($proof->accountId(), $proof->companyId(), $proof->actorId());
        });
    }
}
