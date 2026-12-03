<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application;

use FlexCrm\Modules\Billing\Contracts\AiFinaExporter;
use FlexCrm\Modules\Billing\Domain\BillingScope;

final readonly class ExportAiFinaFactsHandler
{
    public function __construct(private AiFinaExporter $export) {}

    public function execute(BillingScope $scope, ?int $after, int $limit = 100): array
    {
        return $this->export->pull($scope, AiFinaExporter::PRIMARY_CONSUMER, $after, $limit);
    }
}
