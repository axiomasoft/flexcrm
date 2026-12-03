<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application;

use FlexCrm\Modules\Billing\Contracts\AiFinaExporter;
use FlexCrm\Modules\Billing\Domain\BillingScope;

final readonly class AckAiFinaCursorHandler
{
    public function __construct(private AiFinaExporter $export) {}

    public function execute(BillingScope $scope, int $seq): string
    {
        return (string) $this->export->acknowledge($scope, AiFinaExporter::PRIMARY_CONSUMER, $seq);
    }
}
