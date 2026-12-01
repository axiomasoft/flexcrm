<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Lead\Actions;

use FlexCrm\Modules\Crm\Application\Request\Services\ConvertRequestService;
use FlexCrm\Modules\Crm\Domain\Stage\SalesEntity;

final readonly class ConvertLeadAction
{
    public function __construct(private ConvertRequestService $conversion) {}

    /** @return array{entity_type: string, entity_id: string, source_version: int} */
    public function execute(string $id, string $key, string $json): array
    {
        return $this->conversion->convert($id, $key, $json, SalesEntity::Lead);
    }
}
