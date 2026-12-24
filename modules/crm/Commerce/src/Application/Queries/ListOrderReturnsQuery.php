<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexCrm\Modules\Commerce\Infrastructure\Returns\OrderReturnsAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReturnOrderLinesRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lists order returns and computes remaining returnable quantity per line
 * alongside separate statuses for goods, money, and stock.
 */
final readonly class ListOrderReturnsQuery
{
    public function __construct(
        private OrderReturnsAdapter $returns,
        private ReturnOrderLinesRepository $repository,
    ) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        return new JsonResponse($this->execute($id), 200);
    }

    /**
     * @param array<string, int> $shippedByLine orderLineId => shipped quantity
     * @return array<string, mixed>
     */
    public function execute(string $orderId, array $shippedByLine = []): array
    {
        $orderId = strtolower($orderId);
        $items = $this->returns->list($orderId);
        $openByLine = $this->repository->openReturnedQuantitiesByLine($orderId);
        $openRefundMinor = $this->repository->openRefundAmountMinor($orderId);

        $remainingByLine = [];
        foreach ($shippedByLine as $lineId => $shippedQty) {
            $norm = strtolower($lineId);
            $remainingByLine[$norm] = max(0, $shippedQty - ($openByLine[$norm] ?? 0));
        }

        return [
            'orderId' => $orderId,
            'returns' => $items,
            'remainingReturnableByLine' => $remainingByLine,
            'openRefundAmountMinor' => $openRefundMinor,
        ];
    }
}
