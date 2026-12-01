<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Accounting;

use FlexCrm\Modules\SaasBilling\Contracts\AiFinaExportPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use RuntimeException;

final readonly class AiFinaEventPublisher
{
    public const EVENT = 'billing.aifina.fact_emitted';

    public function __construct(private AiFinaExportPort $export) {}

    /**
     * The broker adapter returns true only after durable acceptance.
     * A retry after an uncertain delivery can publish the same sourceFactRef again.
     *
     * @param callable(string, string, array): bool $publish
     */
    public function publishPending(BillingScope $scope, callable $publish, int $limit = 100): int
    {
        $consumer = AiFinaExportPort::PUSH_CONSUMER;
        $channel = 'billing/'.rawurlencode($scope->environment).'/'.rawurlencode($scope->sellerRef).'/accounting-facts';
        $page = $this->export->pull($scope, $consumer, null, $limit);
        foreach ($page['facts'] as $row) {
            if ($publish($channel, self::EVENT, $row) !== true) {
                throw new RuntimeException('AiFina event delivery was not confirmed.');
            }
            $this->export->acknowledge($scope, $consumer, (int) $row['seq']);
        }

        return count($page['facts']);
    }
}
