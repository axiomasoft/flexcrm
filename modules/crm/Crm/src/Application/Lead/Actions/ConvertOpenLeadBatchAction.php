<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Lead\Actions;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Crm\Application\Lead\Ports\LeadModeRepository;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;

final readonly class ConvertOpenLeadBatchAction
{
    public function __construct(
        private AccessPipelinePort $access,
        private LeadModeRepository $settings,
        private ConvertLeadAction $convert,
    ) {}

    /** @return array{converted: int, next_after: ?string} */
    public function execute(?string $after = null): array
    {
        $auth = $this->access->prepare('crm.pipeline.manage', [], input: []);
        $leads = $this->access->execute($auth, function () use ($after): array {
            if ($this->settings->enabled(lock: true)) {
                throw new CrmProblem('lead_mode_enabled', 409, 'Lead mode must be disabled during the drain.');
            }

            return $this->settings->openLeadBatch($after);
        });
        $converted = 0;
        foreach ($leads as $lead) {
            $key = 'lead-drain-'.$lead['id'].'-'.$lead['version'];
            try {
                $this->convert->execute($lead['id'], $key, json_encode(['version' => $lead['version']], JSON_THROW_ON_ERROR));
                $converted++;
            } catch (CrmProblem $error) {
                if ($error->errorCode !== 'lead_already_converted') {
                    throw $error;
                }
            }
        }

        return ['converted' => $converted, 'next_after' => count($leads) === 50 ? $leads[49]['id'] : null];
    }
}
