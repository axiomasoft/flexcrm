<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application;

use FlexCrm\Modules\SaasBilling\Contracts\AiFinaExportPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;

final readonly class ExportAiFinaFactsHandler
{
    public function __construct(private AiFinaExportPort $export) {}

    public function execute(BillingScope $scope, ?int $after, int $limit = 100): array
    {
        return $this->export->pull($scope, AiFinaExportPort::PRIMARY_CONSUMER, $after, $limit);
    }
}
