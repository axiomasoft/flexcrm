<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application;

use FlexCrm\Modules\SaasBilling\Contracts\AiFinaExportPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;

final readonly class AckAiFinaCursorHandler
{
    public function __construct(private AiFinaExportPort $export) {}

    public function execute(BillingScope $scope, int $seq): string
    {
        return (string) $this->export->acknowledge($scope, AiFinaExportPort::PRIMARY_CONSUMER, $seq);
    }
}
