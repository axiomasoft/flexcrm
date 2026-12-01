<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

use FlexCrm\Modules\SaasBilling\Domain\BillingScope;

interface AiFinaExportPort
{
    public const PRIMARY_CONSUMER = 'aifina_gl_primary';
    public const PUSH_CONSUMER = 'aifina_gl_push';

    /**
     * @return array{facts: list<array{seq: string, fact: array}>, next_seq: string}
     */
    public function pull(BillingScope $scope, string $consumer, ?int $after, int $limit): array;

    public function acknowledge(BillingScope $scope, string $consumer, int $sequence): int;
}
