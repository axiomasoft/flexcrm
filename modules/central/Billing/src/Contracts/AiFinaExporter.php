<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Contracts;

use FlexCrm\Modules\Billing\Domain\BillingScope;

interface AiFinaExporter
{
    public const PRIMARY_CONSUMER = 'aifina_gl_primary';
    public const PUSH_CONSUMER = 'aifina_gl_push';

    /**
     * @return array{facts: list<array{seq: string, fact: array}>, next_seq: string}
     */
    public function pull(BillingScope $scope, string $consumer, ?int $after, int $limit): array;

    public function acknowledge(BillingScope $scope, string $consumer, int $sequence): int;
}

if (! interface_exists(AiFinaExportPort::class, false)) {
    class_alias(AiFinaExporter::class, AiFinaExportPort::class);
}
if (! interface_exists('FlexCrm\\Modules\\SaasBilling\\Contracts\\AiFinaExportPort', false)) {
    class_alias(AiFinaExporter::class, 'FlexCrm\\Modules\\SaasBilling\\Contracts\\AiFinaExportPort');
}
