<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Lead\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Lead\Ports\LeadModeRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final readonly class SetLeadModeAction
{
    public function __construct(
        private AccessPipeline $access,
        private LeadModeRepository $settings,
        private SalesEventPublisher $events,
        private SalesCommandReplay $replay,
    ) {}

    /** @param array{key: string, hash: string}|null $command @return array{enabled: bool, open_legacy_leads_count: int} */
    public function execute(string $mode, ?array $command = null): array
    {
        if (!in_array($mode, ['enabled', 'graceful_drain', 'batch_convert_to_deals'], true)) {
            throw SalesProblems::invalidInput();
        }
        try {
            $auth = $this->access->prepare('crm.pipeline.manage', ['mode'], input: ['mode' => $mode]);
        } catch (WireError $error) {
            throw SalesProblems::fromCode($error->errorCode, $error->status, $error->getMessage(), $error->retryable);
        }

        $write = function () use ($mode): array {
            $enabled = $mode === 'enabled';
            $this->settings->setEnabled($enabled);
            $count = $enabled ? 0 : $this->settings->countOpenLeads();
            if ($mode === 'batch_convert_to_deals' && $count > 0) {
                $this->events->publish('crm.lead_mode.batch_convert_requested', 'lead_mode', UuidV7::generate(), 1,
                    ['batch_size' => 50, 'open_legacy_leads_count' => $count]);
            }

            return ['enabled' => $enabled, 'open_legacy_leads_count' => $count];
        };

        try {
            return $this->access->execute($auth,
                fn (): array => $this->replay->execute($auth->companyId, 'crm.settings.lead_mode', $command, $write));
        } catch (WireError $error) {
            throw SalesProblems::fromCode($error->errorCode, $error->status, $error->getMessage(), $error->retryable);
        }
    }
}
